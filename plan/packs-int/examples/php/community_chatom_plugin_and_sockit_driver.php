<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom {

    use Chatom\Documents\Enums\ReferencePolicy;
    use Chatom\Documents\NodeDefinition;
    use Chatom\Operations\Pipeline\CoreStages;
    use Chatom\Operations\Pipeline\Effects;
    use Chatom\Operations\Pipeline\OperationDefinition;
    use Chatom\Operations\Pipeline\Phase;
    use Chatom\Operations\Pipeline\StageDefinition;
    use Chatom\Outbox\Data\OutboxConsumerDefinition;
    use Chatom\Plugins\Contracts\ChatomExtension;
    use Chatom\Plugins\PluginRegistrar as ChatomPluginRegistrar;
    use DateTimeImmutable;
    use DateTimeZone;
    use Edufy\Wire\Client\CallContext;
    use Edufy\Wire\Client\WireClient;
    use Illuminate\Support\Facades\DB;
    use LogicException;
    use Messenger\Application\Ports\Platform\ErasurePortResult;
    use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
    use Packman\Plugins\Data\Plugin\PluginManifest;
    use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

    /**
     * Эталон P8.1 (v4.0; Audit B #13, #53; Audit B2 #51):
     * Миграция `MessengerChatomPlugin` с удалённого `Chatom\Plugins\Contracts\Plugin`
     * на `Packman\Plugins\Contracts\Registry\ExtensionPlugin` + `Chatom\Plugins\Contracts\ChatomExtension`.
     *
     * ВАЖНО:
     * - Единая каноническая версия манифеста во всём плане: `'1.0.0'` (Audit B2 #51).
     * - `PluginManifest` НЕ имеет аргумента `name` — передаются точные `(id, version, requires, databases)`.
     * - Сохранены ВСЕ существующие определения Edufy: `FileReferenceCodec`, оба валидатора вложений,
     *   `OutboxConsumerDefinition` и все 4 фазы `[Authorize, Lock, Reauthorize, Persist]` для
     *   `messenger.hide` и `messenger.release-held`!
     * - Стадия тарифного гейтирования `ValidateTariffEntitlementStage` добавляется ТОЛЬКО в P8.4.
     */
    final class MessengerChatomPlugin implements ChatomExtension, ExtensionPlugin
    {
        public const string HIDE = 'messenger.hide';

        public const string RELEASE = 'messenger.release-held';

        public function manifest(): PluginManifest
        {
            return new PluginManifest(
                id: 'edufy.messenger',
                version: '1.0.0',
                requires: ['chatom.core'],
                databases: ['pgsql'],
            );
        }

        public function register(PackmanPluginRegistrar $registrar): void
        {
            // Packman-слоты/диагностики (при необходимости) регистрируются здесь.
        }

        public function contribute(ChatomPluginRegistrar $registrar): void
        {
            $registrar->node(
                NodeDefinition::make(FileReferenceCodec::SLUG)
                    ->codec(FileReferenceCodec::class)
                    ->reference(ReferencePolicy::Reference)
                    ->interactive(FileReferenceProjector::class),
            );

            $registrar->stage(
                StageDefinition::make('edufy.validate-file-references')
                    ->for('message.send')
                    ->in(Phase::Validate)
                    ->after(CoreStages::VALIDATE_CONTENT)
                    ->handledBy(ValidateFileReferences::class),
            );

            $registrar->stage(
                StageDefinition::make('edufy.validate-file-reference-edit')
                    ->for('message.edit')
                    ->in(Phase::Validate)
                    ->after(CoreStages::VALIDATE_EDIT)
                    ->handledBy(ValidateFileReferences::class),
            );

            $registrar->outboxConsumerDefinition(
                new OutboxConsumerDefinition(NativeMessengerEvents::KEY, NativeMessengerEvents::class),
            );

            $registrar->operation(OperationDefinition::make(self::HIDE)->command(HideMessageCommand::class));
            foreach ([Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist] as $phase) {
                $registrar->stage(
                    StageDefinition::make('edufy.hide-'.$phase->value)
                        ->for(self::HIDE)
                        ->in($phase)
                        ->effects($phase === Phase::Persist ? Effects::Db : Effects::None)
                        ->handledBy(HideMessageStage::class),
                );
            }

            $registrar->operation(OperationDefinition::make(self::RELEASE)->command(ReleaseHeldCommand::class));
            foreach ([Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist] as $phase) {
                $registrar->stage(
                    StageDefinition::make('edufy.release-'.$phase->value)
                        ->for(self::RELEASE)
                        ->in($phase)
                        ->effects($phase === Phase::Persist ? Effects::Db : Effects::None)
                        ->handledBy(ReleaseHeldStage::class),
                );
            }

            // NOTE (P8.4): В P8.4 сюда добавляется StageDefinition::make('edufy.validate-tariff-entitlement')
            // ->for('message.send')->in(Phase::Validate)->after('edufy.validate-file-references')
            // ->handledBy(ValidateTariffEntitlementStage::class).
        }
    }

    /**
     * Решение владельца `Platform` по запросу стирания субъекта (`platform.subject_erasure.authorize`).
     * Строго отделено от исполнения purge: статус `held` унифицирован по всему плану (Audit B3 #5).
     */
    final readonly class SubjectErasureAuthorizationDecision
    {
        /** @param list<array{hold_id: string, reason: string, space_id?: ?string, expires_at?: ?string}> $holds */
        public function __construct(
            public bool $authorized,
            public bool $held,
            public ?string $reason,
            public ?string $authorizationId,
            public array $holds = [],
        ) {}
    }

    /**
     * Клиент проверки полномочий стирания субъекта (v4.0; Audit B2 #5; Audit B3 #5).
     *
     * КРИТИЧНО:
     * - Вызывает выделенный owner-контракт `platform.subject_erasure.authorize` (владелец `Platform`,
     *   передаёт `request_id`, `subject_user_id`, `scope`), а НЕ `platform.transcript_cleanup.authorize`!
     * - НИКОГДА не конструирует `ErasurePortResult(success: true)` самостоятельно: возвращает только
     *   `SubjectErasureAuthorizationDecision(authorized:, held:, reason:, authorizationId:)`.
     */
    final class PlatformSubjectErasureAuthorizer
    {
        public function __construct(
            private readonly WireClient $platformWire,
        ) {}

        public function authorize(string $requestId, string $subjectUserId, string $scopeKind = 'all_spaces'): SubjectErasureAuthorizationDecision
        {
            if (class_exists(DB::class) && DB::getFacadeRoot() !== null && DB::connection()->transactionLevel() > 0) {
                throw new LogicException('PlatformSubjectErasureAuthorizer::authorize() must execute outside SQL transaction (P-3).');
            }

            if (! in_array($scopeKind, ChatomSubjectErasureOrchestrator::ALLOWED_SCOPES, true)) {
                return new SubjectErasureAuthorizationDecision(
                    authorized: false,
                    held: false,
                    reason: 'erasure_invalid_scope',
                    authorizationId: null,
                );
            }

            $reply = $this->platformWire->call('platform.subject_erasure.authorize', [
                'request_id' => $requestId,
                'subject_user_id' => $subjectUserId,
                'scope' => $scopeKind,
            ], new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: [
                    'type' => 'platform',
                    'owner' => 'platform',
                    'id' => null,
                    'purpose' => 'subject_erasure.authorize',
                ],
            ));

            if (! $reply->ok() || ! is_array($reply->data) || ! is_array($reply->data['result'] ?? null)) {
                return new SubjectErasureAuthorizationDecision(
                    authorized: false,
                    held: false,
                    reason: 'platform_subject_erasure_authority_unavailable',
                    authorizationId: null,
                );
            }

            $auth = $reply->data['result'];
            if (($auth['authorized'] ?? false) !== true) {
                return new SubjectErasureAuthorizationDecision(
                    authorized: false,
                    held: false,
                    reason: is_string($auth['denial_reason'] ?? null) && $auth['denial_reason'] !== ''
                        ? $auth['denial_reason']
                        : 'subject_erasure_denied',
                    authorizationId: null,
                );
            }

            if (array_key_exists('scope', $auth) && $auth['scope'] !== $scopeKind) {
                return new SubjectErasureAuthorizationDecision(
                    authorized: false,
                    held: false,
                    reason: 'subject_erasure_scope_mismatch',
                    authorizationId: null,
                );
            }

            $authorizationId = is_string($auth['authorization_id'] ?? null) && $auth['authorization_id'] !== ''
                ? $auth['authorization_id']
                : (is_string($auth['request_id'] ?? null) && $auth['request_id'] !== '' ? $auth['request_id'] : null);

            if ($authorizationId === null) {
                return new SubjectErasureAuthorizationDecision(
                    authorized: false,
                    held: false,
                    reason: 'missing_authorization_id',
                    authorizationId: null,
                );
            }

            /** @var list<array{hold_id: string, reason: string, space_id?: ?string, expires_at?: ?string}> $activeHolds */
            $activeHolds = is_array($auth['holds'] ?? null) ? array_values($auth['holds']) : [];
            $isHeld = ($auth['held'] ?? false) === true || $activeHolds !== [];

            if ($isHeld) {
                return new SubjectErasureAuthorizationDecision(
                    authorized: true,
                    held: true,
                    reason: 'legal_hold_active',
                    authorizationId: $authorizationId,
                    holds: $activeHolds,
                );
            }

            return new SubjectErasureAuthorizationDecision(
                authorized: true,
                held: false,
                reason: null,
                authorizationId: $authorizationId,
                holds: [],
            );
        }
    }

    /**
     * Драйвер обхода всех spaces тенанта и физического стирания сообщений + tombstones в Chatom.
     */
    interface TenantSpaceErasureDriver
    {
        /** @return list<string> Все активные пространства тенанта для scope (например, ['default', 'forum']) */
        public function listTenantSpaces(string $tenantId, string $scopeKind): array;

        /** @return array{messages_purged: int, tombstones_written: int, held_messages: int} */
        public function purgeSubjectInSpace(
            string $tenantId,
            string $spaceId,
            string $subjectUserId,
            string $authorizationId,
        ): array;
    }

    /**
     * Долговечная квитанция завершённого стирания субъекта в Chatom (`msg_erasure_receipts`, P8.1; Audit B4 #20).
     */
    final readonly class ErasureCompletionReceipt
    {
        /** @param list<string> $spacesScanned */
        public function __construct(
            public string $tenantId,
            public string $requestId,
            public string $authorizationId,
            public string $subjectUserId,
            public string $scopeKind,
            public array $spacesScanned,
            public int $messagesPurged,
            public int $tombstonesWritten,
            public DateTimeImmutable $completedAt,
        ) {}
    }

    /**
     * Хранилище идемпотентных квитанций завершённого стирания субъекта (`msg_erasure_receipts`, Audit B4 #20).
     */
    interface ErasureReceiptStore
    {
        public function record(ErasureCompletionReceipt $receipt): void;
    }

    /**
     * Оркестратор стирания субъекта в Chatom (v6.0; Audit B3 #5; Audit B4 #20; Audit B5 #1 P0, #9).
     *
     * КРИТИЧНО:
     * 1. Принимает СТРОГО 3 канонических значения scope-контракта `platform.subject_erasure.authorize`:
     *    `ALLOWED_SCOPES = ['default', 'forum', 'all_spaces']` → точный список целевых spaces `$expectedSpaces`.
     * 2. Вызывает `PlatformSubjectErasureAuthorizer::authorize(...)` ДО любого обхода БД.
     * 3. Если `authorized === false` или `held === true` → немедленно fail-closed:
     *    `ErasurePortResult(implemented: true, success: false, failureReason: 'legal_hold_active')` (при `held`).
     * 4. СТРОГО ДО первого деструктивного вызова `purgeSubjectInSpace()` проверяет ТОЧНОЕ равенство множеств
     *    перечисленных spaces и `$expectedSpaces`:
     *    - пустой список или пропуск обязательного space (`array_diff($expectedSpaces, $enumeratedSpaceKeys) !== []`)
     *      → fail-closed `erasure_required_spaces_missing` (0 purge, 0 receipts);
     *    - ЛЮБОЙ лишний / вне-scope space (`array_diff($enumeratedSpaceKeys, $expectedSpaces) !== []`, например `'forum'`
     *      при авторизации только `'default'`) → fail-closed `erasure_out_of_scope_spaces` (0 purge, 0 receipts, P0 Audit B5 #1)!
     * 5. Итерирует СТРОГО по `$expectedSpaces`, стирает первичные сообщения и записывает tombstones через Chatom.
     * 6. Сохраняет долговечную квитанцию через `ErasureReceiptStore::record(...)` строго ДО возврата
     *    `ErasurePortResult(implemented: true, success: true, counts: ['spaces_scanned' => ..., 'messages_purged' => ...])`!
     */
    final class ChatomSubjectErasureOrchestrator
    {
        /** @var list<string> Обязательные пространства тенанта для полного стирания субъекта */
        public const array REQUIRED_SPACES = ['default', 'forum'];

        /** @var list<string> Все 3 валидных значения scope контракта `platform.subject_erasure.authorize` (Audit B5 #9) */
        public const array ALLOWED_SCOPES = ['default', 'forum', 'all_spaces'];

        public function __construct(
            private readonly PlatformSubjectErasureAuthorizer $authorizer,
            private readonly TenantSpaceErasureDriver $spaceDriver,
            private readonly ErasureReceiptStore $receiptStore,
        ) {}

        public function eraseSubject(
            string $tenantId,
            string $requestId,
            string $subjectUserId,
            string $scopeKind = 'all_spaces',
        ): ErasurePortResult {
            $expectedSpaces = match ($scopeKind) {
                'all_spaces' => self::REQUIRED_SPACES,
                'default' => ['default'],
                'forum' => ['forum'],
                default => null,
            };

            if ($expectedSpaces === null) {
                return new ErasurePortResult(
                    implemented: true,
                    success: false,
                    counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0],
                    failureReason: 'erasure_invalid_scope',
                );
            }

            $decision = $this->authorizer->authorize($requestId, $subjectUserId, $scopeKind);

            if (! $decision->authorized) {
                return new ErasurePortResult(
                    implemented: true,
                    success: false,
                    counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0],
                    failureReason: $decision->reason ?? 'subject_erasure_denied',
                );
            }

            if ($decision->held) {
                return new ErasurePortResult(
                    implemented: true,
                    success: false,
                    counts: [
                        'spaces_scanned' => 0,
                        'messages_purged' => 0,
                        'tombstones_written' => 0,
                        'held' => max(1, count($decision->holds)),
                    ],
                    failureReason: 'legal_hold_active',
                );
            }

            if ($decision->authorizationId === null || $decision->authorizationId === '') {
                return new ErasurePortResult(
                    implemented: true,
                    success: false,
                    counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0],
                    failureReason: 'missing_authorization_id',
                );
            }

            $spaces = $this->spaceDriver->listTenantSpaces($tenantId, $scopeKind);
            $enumeratedSpaceKeys = [];
            foreach ($spaces as $space) {
                if (! is_string($space) || $space === '') {
                    return new ErasurePortResult(
                        implemented: true,
                        success: false,
                        counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0],
                        failureReason: 'erasure_out_of_scope_spaces',
                    );
                }
                $enumeratedSpaceKeys[] = $space;
            }
            $enumeratedSpaceKeys = array_values(array_unique($enumeratedSpaceKeys));

            // 1. Fail-closed: пустой список spaces или пропуск любого обязательного space в пределах scope (Audit B4 #20)!
            if ($enumeratedSpaceKeys === [] || array_diff($expectedSpaces, $enumeratedSpaceKeys) !== []) {
                return new ErasurePortResult(
                    implemented: true,
                    success: false,
                    counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0],
                    failureReason: 'erasure_required_spaces_missing',
                );
            }

            // 2. Fail-closed (P0, Audit B5 #1): любой лишний space вне авторизованного $expectedSpaces
            // (например, 'forum' при авторизации только 'default') отклоняется СТРОГО ДО первого purgeSubjectInSpace()
            // с 0 вызовами purge и 0 квитанциями!
            if (array_diff($enumeratedSpaceKeys, $expectedSpaces) !== []) {
                return new ErasurePortResult(
                    implemented: true,
                    success: false,
                    counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0],
                    failureReason: 'erasure_out_of_scope_spaces',
                );
            }

            $spacesScanned = 0;
            $messagesPurged = 0;
            $tombstonesWritten = 0;
            $heldMessages = 0;

            // Итерируем СТРОГО по проверенному $expectedSpaces (никогда по невалидированному списку драйвера)!
            foreach ($expectedSpaces as $spaceId) {
                $outcome = $this->spaceDriver->purgeSubjectInSpace(
                    tenantId: $tenantId,
                    spaceId: $spaceId,
                    subjectUserId: $subjectUserId,
                    authorizationId: $decision->authorizationId,
                );
                $spacesScanned++;
                $messagesPurged += max(0, (int) ($outcome['messages_purged'] ?? 0));
                $tombstonesWritten += max(0, (int) ($outcome['tombstones_written'] ?? 0));
                $heldMessages += max(0, (int) ($outcome['held_messages'] ?? 0));
            }

            if ($heldMessages > 0) {
                return new ErasurePortResult(
                    implemented: true,
                    success: false,
                    counts: [
                        'spaces_scanned' => $spacesScanned,
                        'messages_purged' => $messagesPurged,
                        'tombstones_written' => $tombstonesWritten,
                        'held' => $heldMessages,
                    ],
                    failureReason: 'legal_hold_active',
                );
            }

            // Фиксируем долговечную квитанцию завершённого стирания СТРОГО ДО возврата success: true (Audit B4 #20)!
            $this->receiptStore->record(new ErasureCompletionReceipt(
                tenantId: $tenantId,
                requestId: $requestId,
                authorizationId: $decision->authorizationId,
                subjectUserId: $subjectUserId,
                scopeKind: $scopeKind,
                spacesScanned: $expectedSpaces,
                messagesPurged: $messagesPurged,
                tombstonesWritten: $tombstonesWritten,
                completedAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            ));

            return new ErasurePortResult(
                implemented: true,
                success: true,
                counts: [
                    'spaces_scanned' => $spacesScanned,
                    'messages_purged' => $messagesPurged,
                    'tombstones_written' => $tombstonesWritten,
                    'held' => 0,
                ],
                failureReason: null,
            );
        }
    }
}

namespace Social\Infrastructure\SocKit {

    use Edufy\Wire\Client\CallContext;
    use Edufy\Wire\Client\WireClient;
    use Illuminate\Support\Facades\DB;
    use LogicException;
    use SocKit\Actors\Enums\ActorKind;
    use SocKit\Actors\Enums\ContextProvenance;
    use SocKit\Audience\Contracts\ActionAuthorizer;
    use SocKit\Audience\Data\ActionRequest;
    use SocKit\Audience\Data\AuthorizationDecision;
    use SocKit\Operations\Data\OperationHandle;
    use SocKit\Posts\Contracts\MediaResolver;
    use SocKit\Posts\Data\MediaReference;
    use SocKit\Surfaces\Data\SurfaceKindId;

    /**
     * Каноническое 1:1 отображение валидных dotted `SocKit\Surfaces\Data\SurfaceKindId`
     * (`~^[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)+$~D`)
     * на 7 ключей `PrivacyFloor` из `modules/community/Social/config/social.php` (v5.0; Audit B4 #2).
     *
     * Используется ОДИНАКОВО в `EdufySocKitRoleAuthorizer` И `TariffGatedActionAuthorizer`.
     */
    final class EdufySurfaceKindMap
    {
        /** @var array<string, string> */
        public const array TO_PRIVACY_FLOOR = [
            'edufy.class-community' => 'class_community',
            'edufy.school-community' => 'school_community',
            'edufy.club' => 'club',
            'edufy.subject' => 'subject',
            'edufy.school-public' => 'school_public',
            'edufy.platform-announcements' => 'platform_announcements',
            'edufy.tenant-default' => 'tenant_default',
        ];

        public static function privacyFloorKey(SurfaceKindId $kind): ?string
        {
            return self::TO_PRIVACY_FLOOR[$kind->value] ?? null;
        }
    }

    /**
     * Поставщик audience-bound credential (`community`) текущего актора (Audit B2 #34).
     * `ReferenceVisibilityHandler` (`modules/files/Files/src/Presentation/Internal/ReferenceVisibilityHandler.php:45-50`)
     * требует: caller === 'community', scope.type === 'school', валидный UUID в scope.id,
     * scope.purpose === 'references.visibility' и непустой `actorCredential` (проверяемый через `identity.principals.validate`
     * с `audience: 'community'`).
     */
    interface CommunityActorCredentialProvider
    {
        public function credentialForHandle(OperationHandle $handle): ?string;
    }

    /**
     * Снимок членства актора в целевой школе/контуре, его ролей и запрошенного scope для проверки `PrivacyFloor` (Audit B3 #2).
     */
    final readonly class EdufySocialActorPolicySnapshot
    {
        /** @param list<string> $roles */
        public function __construct(
            public bool $belongsToTargetSchool,
            public bool $belongsToTargetContour,
            public ?string $contourLevel,
            public ?string $requestedScope,
            public array $roles,
        ) {}
    }

    /**
     * Порт разрешения членства, контура и ролей актора для `EdufySocKitRoleAuthorizer` (fail-closed при отсутствии данных!).
     */
    interface EdufySocialActorPolicyReader
    {
        public function resolve(ActionRequest $request): EdufySocialActorPolicySnapshot;
    }

    /**
     * Конкретный базовый авторизатор ролей, членства в школе/контуре и 7 поверхностей `PrivacyFloor` (v5.0; Audit B2 #52; Audit B3 #2; Audit B4 #2, #3).
     *
     * КРИТИЧНО (Audit B3 #2; Audit B4 #2, #3):
     * - НИКОГДА не возвращает безусловный `allow`!
     * - Fail-closed проверяет:
     *   1. Отображение валидного dotted `SurfaceKindId` через `EdufySurfaceKindMap::privacyFloorKey()` в точную 7-строчную матрицу `modules/community/Social/config/social.php`;
     *   2. Аутентификацию актора и абсолютный запрет `ai_agent` (`S19`);
     *   3. Для `'sockit.events.deliver'` (`OutboxRelay.php:164-168`): допускает СТРОГО воркер релея
     *      (`ContextProvenance::Worker` + `ActorKind::Service|System` в рамках целевой школы), отклоняя обычных пользователей;
     *   4. Принадлежность актора целевой школе и целевому контуру (чужая школа / чужой контур / неверный `contour_level` → `deny`!);
     *   5. `PrivacyFloor`: `allowed_scopes`, `max_scope`, `minor_max_scope`, `minor_default_scope`, `contour_levels`
     *      (включая безусловный отказ несовершеннолетнему на `edufy.school-public` и `edufy.platform-announcements`, и отказ `'group'`
     *      на `edufy.class-community`/`edufy.school-community` — `S17`!);
     *   6. Валидность роли актора для read / write / group / moderation действий (неизвестное действие → fail-closed `deny`!).
     * - Внедряется в `TariffGatedActionAuthorizer` по КОНКРЕТНОМУ классу (разрывает DI-цикл на `ActionAuthorizer`).
     */
    final class EdufySocKitRoleAuthorizer implements ActionAuthorizer
    {
        /** @var array<string, int> Ранг открытости scope (строго возрастающий) */
        private const array SCOPE_RANKS = [
            'direct' => 1,
            'group' => 2,
            'contour' => 3,
            'platform' => 4,
            'public' => 5,
        ];

        /**
         * Побитовая копия 7-строчной матрицы `modules/community/Social/config/social.php:9-65`.
         *
         * @var array<string, array{
         *   allowed_scopes: list<string>,
         *   default_scope: string,
         *   max_scope: string,
         *   minor_max_scope: string,
         *   minor_default_scope: string,
         *   contour_levels: list<string>
         * }>
         */
        public const array DEFAULT_PRIVACY_FLOORS = [
            'tenant_default' => [
                'allowed_scopes' => ['contour', 'group', 'direct'],
                'default_scope' => 'contour',
                'max_scope' => 'contour',
                'minor_max_scope' => 'contour',
                'minor_default_scope' => 'contour',
                'contour_levels' => ['class', 'school'],
            ],
            'class_community' => [
                'allowed_scopes' => ['contour', 'direct'],
                'default_scope' => 'contour',
                'max_scope' => 'contour',
                'minor_max_scope' => 'contour',
                'minor_default_scope' => 'contour',
                'contour_levels' => ['class'],
            ],
            'school_community' => [
                'allowed_scopes' => ['contour', 'direct'],
                'default_scope' => 'contour',
                'max_scope' => 'contour',
                'minor_max_scope' => 'contour',
                'minor_default_scope' => 'contour',
                'contour_levels' => ['school'],
            ],
            'club' => [
                'allowed_scopes' => ['group', 'direct'],
                'default_scope' => 'group',
                'max_scope' => 'group',
                'minor_max_scope' => 'group',
                'minor_default_scope' => 'group',
                'contour_levels' => [],
            ],
            'subject' => [
                'allowed_scopes' => ['group', 'direct'],
                'default_scope' => 'group',
                'max_scope' => 'group',
                'minor_max_scope' => 'group',
                'minor_default_scope' => 'group',
                'contour_levels' => [],
            ],
            'school_public' => [
                'allowed_scopes' => ['public'],
                'default_scope' => 'public',
                'max_scope' => 'public',
                'minor_max_scope' => 'direct',
                'minor_default_scope' => 'direct',
                'contour_levels' => [],
            ],
            'platform_announcements' => [
                'allowed_scopes' => ['platform', 'public'],
                'default_scope' => 'platform',
                'max_scope' => 'public',
                'minor_max_scope' => 'direct',
                'minor_default_scope' => 'direct',
                'contour_levels' => [],
            ],
        ];

        /** @var list<string> */
        private const array MEMBER_ROLES = [
            'student',
            'parent',
            'teacher',
            'curator',
            'moderator',
            'school_admin',
            'school_director',
            'platform_admin',
        ];

        /** @var list<string> */
        private const array GROUP_ADMIN_ROLES = [
            'teacher',
            'curator',
            'moderator',
            'school_admin',
            'school_director',
            'platform_admin',
        ];

        /** @var list<string> */
        private const array MODERATION_ROLES = [
            'moderator',
            'school_admin',
            'school_director',
            'platform_admin',
        ];

        /** @var list<string> Реальные read-действия SocKit (PostStore / GroupStore / ReactionProjection / Envelope; Audit B5 #11) */
        private const array READ_ACTIONS = [
            'posts.read',
            'groups.read',
            'reactions.read',
            'reactions.counts',
            'reactions.summary',
            'sockit.surfaces.get',
        ];

        /** @var list<string> Реальные write-действия SocKit (PostMutation / PostLifecycleMutation / ReactionMutation / MembershipMutation; Audit B5 #11) */
        private const array WRITE_ACTIONS = [
            'posts.create',
            'posts.edit',
            'posts.publish',
            'posts.delete',
            'posts.audience',
            'reactions.add',
            'reactions.remove',
            'groups.join',
            'groups.leave',
        ];

        /** @var list<string> Реальные group-admin действия SocKit (GroupMutation / MembershipMutation; Audit B5 #11) */
        private const array GROUP_ADMIN_ACTIONS = [
            'groups.create',
            'groups.policy',
            'groups.approve',
            'groups.invite',
            'groups.add_member',
            'groups.remove_member',
        ];

        /** @var list<string> Реальные moderation/surface-admin действия SocKit (PostLifecycleMutation / ReactionProjection / SurfaceMutation; Audit B5 #11) */
        private const array MODERATION_ACTIONS = [
            'posts.hold',
            'posts.reject',
            'posts.hide',
            'posts.restore',
            'reactions.rebuild',
            'sockit.surfaces.create',
            'sockit.surfaces.archive',
            'sockit.surfaces.resume',
            'sockit.surfaces.delete',
        ];

        /**
         * @param array<string, array{
         *   allowed_scopes: list<string>,
         *   default_scope: string,
         *   max_scope: string,
         *   minor_max_scope: string,
         *   minor_default_scope: string,
         *   contour_levels: list<string>
         * }> $privacyFloors
         */
        public function __construct(
            private readonly EdufySocialActorPolicyReader $actorPolicy,
            private readonly array $privacyFloors = self::DEFAULT_PRIVACY_FLOORS,
        ) {}

        public function decide(ActionRequest $request): AuthorizationDecision
        {
            $surfaceFloorKey = EdufySurfaceKindMap::privacyFloorKey($request->surface->kind);
            $floor = $surfaceFloorKey !== null ? ($this->privacyFloors[$surfaceFloorKey] ?? null) : null;
            if (! is_array($floor)) {
                return AuthorizationDecision::deny('privacy.unknown_surface');
            }

            if ($request->actor->actor?->type === 'ai_agent') {
                return AuthorizationDecision::deny('actor.ai_agent_forbidden');
            }

            if ($request->actor->kind === ActorKind::Anonymous || $request->actor->actor === null) {
                return AuthorizationDecision::deny('actor.unauthenticated');
            }

            // OutboxRelay (`OutboxRelay.php:164-168` + `ActorContexts::forWorker()`):
            // действие `'sockit.events.deliver'` допускается СТРОГО для воркера релея
            // (`ContextProvenance::Worker` + `ActorKind::Service|System` в рамках целевой школы),
            // и ЖЁСТКО отклоняется для обычных пользователей и не-воркерных контекстов (Audit B4 #3)!
            if ($request->action === 'sockit.events.deliver') {
                $isRelayWorker = $request->actor->provenance === ContextProvenance::Worker
                    && in_array($request->actor->kind, [ActorKind::Service, ActorKind::System], true);
                if (! $isRelayWorker) {
                    return AuthorizationDecision::deny('roles.worker_delivery_required');
                }

                $workerSnapshot = $this->actorPolicy->resolve($request);
                if ($request->surface->host->type === 'school' && ! $workerSnapshot->belongsToTargetSchool) {
                    return AuthorizationDecision::deny('contour.foreign_school_denied');
                }

                return AuthorizationDecision::allow('roles.outbox_worker_delivery_allowed');
            }

            $snapshot = $this->actorPolicy->resolve($request);

            // 1. Проверка принадлежности актора целевой школе и целевому контуру (foreign school / foreign contour -> deny!).
            if ($request->surface->host->type === 'school' && ! $snapshot->belongsToTargetSchool) {
                return AuthorizationDecision::deny('contour.foreign_school_denied');
            }

            if ($floor['contour_levels'] !== []) {
                if (
                    ! $snapshot->belongsToTargetContour
                    || $snapshot->contourLevel === null
                    || ! in_array($snapshot->contourLevel, $floor['contour_levels'], true)
                ) {
                    return AuthorizationDecision::deny('contour.foreign_or_mismatched_contour');
                }
            }

            // 2. Проверка PrivacyFloor из 7-строчной матрицы social.php (включая отказ несовершеннолетним на school_public / platform_announcements).
            $isMinor = $request->actor->isMinorForPolicy();
            $effectiveScope = $snapshot->requestedScope ?? ($isMinor ? $floor['minor_default_scope'] : $floor['default_scope']);

            $effectiveRank = self::SCOPE_RANKS[$effectiveScope] ?? null;
            $maxRank = self::SCOPE_RANKS[$floor['max_scope']] ?? null;
            $minorMaxRank = self::SCOPE_RANKS[$floor['minor_max_scope']] ?? null;
            if ($effectiveRank === null || $maxRank === null || $minorMaxRank === null) {
                return AuthorizationDecision::deny('privacy.invalid_floor_configuration');
            }

            if ($isMinor && $effectiveRank > $minorMaxRank) {
                return AuthorizationDecision::deny('privacy.minor_max_scope_exceeded');
            }

            if (! in_array($effectiveScope, $floor['allowed_scopes'], true)) {
                return AuthorizationDecision::deny(
                    $isMinor ? 'privacy.minor_surface_scope_denied' : 'privacy.scope_not_allowed_for_surface',
                );
            }

            if ($effectiveRank > $maxRank) {
                return AuthorizationDecision::deny('privacy.max_scope_exceeded');
            }

            // 3. Проверка валидной роли для read / write / group / moderation действий.
            if ($snapshot->roles === []) {
                return AuthorizationDecision::deny('roles.missing_role');
            }

            $action = $request->action;

            if (in_array($action, self::READ_ACTIONS, true)) {
                return $this->hasAnyRole($snapshot->roles, self::MEMBER_ROLES)
                    ? AuthorizationDecision::allow('roles.read_allowed')
                    : AuthorizationDecision::deny('roles.read_role_required');
            }

            if (in_array($action, self::WRITE_ACTIONS, true)) {
                if ($surfaceFloorKey === 'platform_announcements') {
                    return $this->hasAnyRole($snapshot->roles, ['platform_admin'])
                        ? AuthorizationDecision::allow('roles.platform_write_allowed')
                        : AuthorizationDecision::deny('roles.platform_admin_required');
                }

                if ($surfaceFloorKey === 'school_public') {
                    return $this->hasAnyRole($snapshot->roles, self::MODERATION_ROLES)
                        ? AuthorizationDecision::allow('roles.school_public_write_allowed')
                        : AuthorizationDecision::deny('roles.school_staff_required');
                }

                return $this->hasAnyRole($snapshot->roles, self::MEMBER_ROLES)
                    ? AuthorizationDecision::allow('roles.write_allowed')
                    : AuthorizationDecision::deny('roles.write_role_required');
            }

            if (in_array($action, self::GROUP_ADMIN_ACTIONS, true)) {
                return $this->hasAnyRole($snapshot->roles, self::GROUP_ADMIN_ROLES)
                    ? AuthorizationDecision::allow('roles.group_admin_allowed')
                    : AuthorizationDecision::deny('roles.group_admin_required');
            }

            if (in_array($action, self::MODERATION_ACTIONS, true)) {
                return $this->hasAnyRole($snapshot->roles, self::MODERATION_ROLES)
                    ? AuthorizationDecision::allow('roles.moderation_allowed')
                    : AuthorizationDecision::deny('roles.moderation_role_required');
            }

            return AuthorizationDecision::deny('roles.unknown_action_denied');
        }

        /**
         * @param  list<string>  $actorRoles
         * @param  list<string>  $requiredRoles
         */
        private function hasAnyRole(array $actorRoles, array $requiredRoles): bool
        {
            return array_intersect($actorRoles, $requiredRoles) !== [];
        }
    }

    /**
     * Эталон P8.3 (v4.0; Audit B #7, #14; Audit B2 #34):
     * Реализует точный SPI `SocKit\Posts\Contracts\MediaResolver`:
     *   `associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision`
     *
     * - Извлекает и валидирует школьный UUID (`$schoolUuid`) из `$handle->surface->host` / `$handle->actor->installation`.
     * - Передаёт `scope: ['type' => 'school', 'owner' => 'files', 'id' => $schoolUuid, 'purpose' => 'references.visibility']`
     *   и реальный audience-bound `actorCredential` (audience `'community'`), точно удовлетворяя
     *   `ReferenceVisibilityHandler.php:45-50`!
     */
    final class EdufySocKitMediaResolver implements MediaResolver
    {
        private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

        public function __construct(
            private readonly WireClient $filesWire,
            private readonly CommunityActorCredentialProvider $actorCredentials,
        ) {}

        public function associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision
        {
            if (class_exists(DB::class) && DB::getFacadeRoot() !== null && DB::connection()->transactionLevel() > 0) {
                throw new LogicException('EdufySocKitMediaResolver::associate() must execute outside SQL transaction (P-3).');
            }

            if ($media->owner !== 'files') {
                return AuthorizationDecision::deny('media.unsupported_owner');
            }

            $actorRef = $handle->actor->actor;
            if ($actorRef === null) {
                return AuthorizationDecision::deny('media.anonymous_actor_forbidden');
            }

            // ReferenceVisibilityHandler.php:45-50: требуется валидный школьный UUID в scope.id и audience-bound actorCredential!
            $schoolUuid = $handle->surface->host->type === 'school'
                ? $handle->surface->host->value
                : $handle->actor->installation->id;

            if (! is_string($schoolUuid) || preg_match(self::UUID_PATTERN, $schoolUuid) !== 1) {
                return AuthorizationDecision::deny('media.invalid_school_scope');
            }

            $actorCredential = $this->actorCredentials->credentialForHandle($handle);
            if ($actorCredential === null || $actorCredential === '') {
                return AuthorizationDecision::deny('media.missing_actor_credential');
            }

            $context = new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: [
                    'type' => 'school',
                    'owner' => 'files',
                    'id' => strtolower($schoolUuid),
                    'purpose' => 'references.visibility',
                ],
                actorCredential: $actorCredential,
            );

            $result = $this->filesWire->call('files.references.visibility', [
                'actor_id' => $actorRef->id,
                'file_ids' => [$media->id],
            ], $context);

            if (! $result->ok() || ! is_array($result->data)) {
                return AuthorizationDecision::unknown('media.files_visibility_unavailable');
            }

            /** @var list<array{file_id: string, visible: bool}> $grants */
            $grants = $result->data['result']['grants'] ?? [];
            foreach ($grants as $grant) {
                if (($grant['file_id'] ?? null) === $media->id && ($grant['visible'] ?? false) === true) {
                    return AuthorizationDecision::allow('media.files_visibility_granted');
                }
            }

            return AuthorizationDecision::deny('media.files_visibility_denied');
        }
    }

    /**
     * Эталон P8.4 (v5.0; Audit B #14, #43, #44; Audit B2 #52; Audit B3 #2; Audit B4 #2, #3):
     * Реализует точный SPI `SocKit\Audience\Contracts\ActionAuthorizer::decide(ActionRequest): AuthorizationDecision`.
     *
     * КРИТИЧНО (B2 #52, B3 #2, B4 #2, #3):
     * - Конструктор принимает КОНКРЕТНЫЙ `EdufySocKitRoleAuthorizer $inner` (а НЕ интерфейс `ActionAuthorizer`),
     *   что полностью исключает бесконечный цикл DI при глобальной привязке
     *   `ActionAuthorizer::class => TariffGatedActionAuthorizer::class` в `SocialServiceProvider`!
     * - Сначала ВСЕГДА исполняет реальный fail-closed `$this->inner->decide($request)` (членство/контур/7-row PrivacyFloor/роли/`sockit.events.deliver`).
     * - Использует `EdufySurfaceKindMap::privacyFloorKey($request->surface->kind)` для отображения dotted `SurfaceKindId` в ключ `social.php`.
     * - Проверяет реальные SocKit actions (`groups.create`, `groups.policy`, `posts.create@school_public` из `edufy.school-public`).
     * - НИКОГДА не ослабляет `PrivacyFloor` (S17) и НИКОГДА не блокирует чтение, `sockit.events.deliver`, скрытие, удаление, модерацию и кризис (S18).
     */
    final class TariffGatedActionAuthorizer implements ActionAuthorizer
    {
        /** @var array<string, true> Поверхности, создание/промоушн публикаций на которых требует тарифного права */
        private const array PAID_SURFACES = [
            'school_public' => true,
            'club' => true,
        ];

        /** @var array<string, string> Реальные action names из SocKit GroupMutation / PostMutation / PostLifecycleMutation */
        private const array PAID_ACTION_REQUIREMENTS = [
            'groups.create' => 'community.social:clubs_enabled',
            'groups.policy' => 'community.social:clubs_enabled',
            'posts.create@school_public' => 'community.social:showcase_promote_enabled',
            'posts.publish@school_public' => 'community.social:showcase_promote_enabled',
        ];

        public function __construct(
            private readonly EdufySocKitRoleAuthorizer $inner,
            private readonly WireClient $commerceWire,
        ) {}

        public function decide(ActionRequest $request): AuthorizationDecision
        {
            // 1. Всегда сначала проверяем базовые роли, членство/контур, возрастной порог и 7-строчный PrivacyFloor.
            $base = $this->inner->decide($request);
            if (! $base->isAllowed()) {
                return $base;
            }

            // 2. Отображаем dotted SocKit SurfaceKindId в канонический ключ social.php (Audit B4 #2).
            $surfaceFloorKey = EdufySurfaceKindMap::privacyFloorKey($request->surface->kind);
            if ($surfaceFloorKey === null) {
                return AuthorizationDecision::deny('privacy.unknown_surface');
            }

            // 3. Определяем, относится ли действие к платным коммерческим функциям.
            $actionKey = $request->action;
            $surfaceActionKey = $actionKey.'@'.$surfaceFloorKey;

            $requirement = self::PAID_ACTION_REQUIREMENTS[$surfaceActionKey]
                ?? self::PAID_ACTION_REQUIREMENTS[$actionKey]
                ?? null;

            // Чтение, доставка outbox-релея (`sockit.events.deliver`), модерация, скрытие, удаление, кризис и бесплатные школьные ленты НИКОГДА не зависят от Commerce!
            if ($requirement === null) {
                if (isset(self::PAID_SURFACES[$surfaceFloorKey]) && str_starts_with($actionKey, 'posts.promote')) {
                    return AuthorizationDecision::deny('tariff.unknown_paid_action');
                }

                return $base;
            }

            if (class_exists(DB::class) && DB::getFacadeRoot() !== null && DB::connection()->transactionLevel() > 0) {
                throw new LogicException('TariffGatedActionAuthorizer::decide() must execute outside SQL transaction (P-3).');
            }

            [$featureKey, $attribute] = explode(':', $requirement, 2);
            $schoolId = $request->surface->host->type === 'school'
                ? $request->surface->host->value
                : $request->actor->installation->id;

            $actorId = $request->actor->actor?->id ?? 'anonymous';
            $context = new CallContext(
                operationId: CallContext::uuid(),
                correlationId: CallContext::uuid(),
                scope: [
                    'type' => 'school',
                    'owner' => 'commerce',
                    'id' => $schoolId,
                    'purpose' => 'entitlements.check_many',
                ],
            );

            $result = $this->commerceWire->call('commerce.entitlements.check_many', [
                'actor_ref' => 'user:'.$actorId,
                'beneficiary_ref' => 'school:'.$schoolId,
                'service_contexts' => ['school_lesson'],
                'feature_keys' => [$featureKey],
                'include_wallets' => false,
            ], $context);

            // Fail-closed для платного коммерческого действия при недоступности Commerce.
            if (! $result->ok() || ! is_array($result->data)) {
                return AuthorizationDecision::deny('tariff.commerce_unavailable');
            }

            $feature = $result->data['result']['features'][$featureKey] ?? null;
            $outcome = is_array($feature) ? ($feature['outcome'] ?? 'deny') : 'deny';
            $attrs = is_array($feature) ? ($feature['evaluated_attributes'] ?? []) : [];

            if ($outcome !== 'allow' || (($attrs[$attribute] ?? false) !== true)) {
                return AuthorizationDecision::deny('tariff.entitlement_required');
            }

            return AuthorizationDecision::allow('tariff.entitlement_granted');
        }
    }
}
