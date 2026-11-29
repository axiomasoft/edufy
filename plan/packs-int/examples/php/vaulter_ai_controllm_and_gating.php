<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Satellites;

use Closure;
use Edufy\Wire\Client\CallContext as WireCallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Contracts\ResumableOfficeExecutor;
use Vaulter\Ai\Core\Data\CallContext as AiCallContext;
use Vaulter\Ai\Core\Data\HostProfile;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Data\OfficeRun;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Operations\RunStateReducer;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Documents\Contracts\CollaborationProtocolDriver;
use Vaulter\Documents\Data\Collaboration\CollaborationGrant;
use Vaulter\Documents\Data\Collaboration\CollaborationMode;
use Vaulter\Documents\Data\Collaboration\CollaborationSession;

/**
 * Эталон Спецификации 11 (Audit A2 #34-#38; Audit B2 #35-#36; Audit A3 #19, #20, #21, #24; Audit B3 #19):
 * Реальная интеграция спутников Vaulter (`vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`,
 * `vaulter-sheets`) с `ControLLM` (`apps/ai`) и `Tariffler` (`apps/commerce`) в сервисе `apps/files`.
 *
 * Все сигнатуры сверены дословно с upstream SPI и Edufy Wire:
 * - `Edufy\Wire\Client\WireClient::call(string $operationId, array $payload, CallContext $context): WireResult`
 *   (именованный аргумент `operationId:`, НЕ `id:`! Ошибка читается из `$result->error`, НЕ `$result->errorCode`!)
 * - `EdufyControLlmPort`:
 *   - Получает audience-bound `actorCredential` (аудитория `'ai'` через `ActorCredentialProvider` /
 *     `identity.principals.exchange`) и передаёт его в `WireCallContext` для ОБОИХ вызовов
 *     `ai.runs.request` и `ai.runs.events.read` (Audit A3 #19 + B3 #19)!
 *   - Привязывает retry-идентичность в `VaulterAiTurnAttemptStore` СТРОГО к исходному ходу
 *     `($context->tenantId, $runId, $sourceEventId, $turnSeq)` (НЕ к голому хешу сообщений!) и
 *     отдельно сохраняет/проверяет `$fullInputDigest` (SHA-256 канонического JSON включая полные
 *     определения/схемы инструментов, сообщения, профиль и ревизию), отклоняя конфликт схем
 *     инструментов исключением `TurnRetryInputConflictException` (Audit A3 #24)!
 *   - Читает асинхронные события через `ai.runs.events.read` до терминального статуса перед `finish`.
 * - `commerce.entitlements.check_many`: `payload.service_contexts` (массив!), `actor_ref` строго
 *   нормализуется в канонический формат `^user:<uuid>$` (`TariffGatedCollaborationProtocolDriver::normalizeActorRef`,
 *   Audit A3 #20), ответ читается из `data.result.features[$featureKey]['outcome'] === 'allow'`.
 * - Единые ключи фич:
 *     `vaulter.ai.documents`, `vaulter.ai.sheets`, `vaulter.collab.realtime`,
 *     `vaulter.editor_pro.review`, `vaulter.sheets.realtime`.
 * - `HostProfile` заполняется ценами `inputCostMicrosPerMillion` и `outputCostMicrosPerMillion` из
 *   подписанного `ControLLM` `RateCardSnapshot`, чтобы `HostProfile::exceedsUsageBudget()` работал по деньгам!
 * - `TarifflerVaulterAiHostPolicy::allowedCommands()` проверяет доверенный `$resource->resourceType`
 *   (НЕ незаполняемый `metadata['document_type']`!).
 * - `EdufyResumableOfficeExecutor implements ResumableOfficeExecutor` повторяет жизненный цикл
 *   upstream `AgenToolsOfficeExecutor.php:115-175`: проверка profile/revision/executor ->
 *   `Runs::claimLease()` -> обработка потока (персистирование текста/usage и диспетчеризация
 *   инструментов через `StepCommitCoordinator`/`Office`) -> `RunStateReducer::reduce()` ->
 *   `Runs::finishRun()` (или `Runs::releaseLease(..., 'reconcile')` при `Throwable`) ->
 *   возврат `$this->runs->find($context, $runId) ?? $run` (Audit A3 #21)!
 * - Два РАЗДЕЛЬНЫХ декоратора `TariffGatedCollaborationProtocolDriver`:
 *     `yjs` (`HocuspocusCollaborationDriver`) -> `featureKey: 'vaulter.collab.realtime'`
 *     `univer-sheets` (`WorkbookRoomDriver`)  -> `featureKey: 'vaulter.sheets.realtime'`
 */

/**
 * Поставщик короткоживущего audience-bound `actor_credential` (через `identity.principals.exchange`)
 * для авторизованных межсервисных вызовов от имени актора (в т.ч. `audience: 'ai'`).
 */
interface ActorCredentialProvider
{
    public function forAudience(string $schoolId, string $actorId, string $audience, string $purpose): string;
}

/**
 * Каноническая идентичность попытки одного хода Vaulter-AI, жёстко привязанная к порождающему
 * запуску (`tenantId`, `runId`, `sourceEventId`, `turnSeq`).
 * Два независимых запуска с одинаковым текстом промпта имеют разные `(runId, sourceEventId)`
 * и НИКОГДА не переиспользуют чужой `operationId`/`task_id` (Audit A3 #24).
 */
final readonly class TurnAttemptIdentity
{
    public function __construct(
        public string $tenantId,
        public string $runId,
        public string $sourceEventId,
        public int $turnSeq,
    ) {
        if ($tenantId === '' || $runId === '' || $sourceEventId === '' || $turnSeq < 1) {
            throw new InvalidArgumentException('TurnAttemptIdentity requires non-empty tenantId, runId, sourceEventId and turnSeq >= 1.');
        }
    }

    public function key(): string
    {
        return sprintf('%s:%s:%s:%d', $this->tenantId, $this->runId, $this->sourceEventId, $this->turnSeq);
    }
}

final readonly class StoredTurnAttempt
{
    public function __construct(
        public string $operationId,
        public string $inputDigest,
        public ?string $taskId = null,
    ) {}
}

final class TurnRetryInputConflictException extends RuntimeException {}

/**
 * Хранилище попыток ходов Vaulter-AI (Audit A3 #24):
 * индексируется СТРОГО по `TurnAttemptIdentity(tenantId, runId, sourceEventId, turnSeq)` и
 * отдельно сохраняет/проверяет `$fullInputDigest` (включая полные определения/схемы инструментов).
 */
interface VaulterAiTurnAttemptStore
{
    public function find(TurnAttemptIdentity $identity): ?StoredTurnAttempt;

    /**
     * Атомарно возвращает существующую попытку для данного `$identity` или создаёт новую со стабильным
     * `operationId` и `$fullInputDigest`. При несовпадении `$fullInputDigest` на ретрае того же хода
     * ОБЯЗАН бросить `TurnRetryInputConflictException`.
     *
     * @throws TurnRetryInputConflictException
     */
    public function reserveOrVerify(TurnAttemptIdentity $identity, string $fullInputDigest): StoredTurnAttempt;

    /**
     * Привязывает `task_id`, полученный от `ai.runs.request`, к уже зарезервированной попытке.
     *
     * @throws TurnRetryInputConflictException
     */
    public function rememberTaskId(TurnAttemptIdentity $identity, string $fullInputDigest, string $taskId): void;
}

/**
 * Поставщик проверенных расценок активного подписанного `ControLLM` `RateCardSnapshot`
 * (в микроединицах за 1 000 000 токенов) для `HostProfile::exceedsUsageBudget()`.
 */
interface SignedRateCardPricingReader
{
    /**
     * @return array{input_cost_micros_per_million: int, output_cost_micros_per_million: int, card_digest: string}
     */
    public function pricingFor(string $rateCardSlug, string $model): array;
}

/**
 * Общий клиент проверки прав тенанта через `commerce.entitlements.check_many` (fail-closed!).
 */
final readonly class CommerceEntitlementChecker
{
    public function __construct(
        private WireClient $commerceWireClient,
    ) {}

    /**
     * @param  list<string>  $featureKeys
     * @param  list<string>  $serviceContexts
     * @return array<string, array{allowed: bool, evaluated_attributes: array<string, mixed>}>
     */
    public function checkMany(
        string $tenantId,
        string $actorRef,
        array $featureKeys,
        array $serviceContexts = ['school_lesson'],
        string $purpose = 'entitlements.check_many',
    ): array {
        $deniedAll = [];
        foreach ($featureKeys as $key) {
            $deniedAll[$key] = ['allowed' => false, 'evaluated_attributes' => []];
        }

        if ($tenantId === '' || $featureKeys === []) {
            return $deniedAll;
        }

        $normalizedActorRef = TariffGatedCollaborationProtocolDriver::normalizeActorRef($actorRef);

        $opId = WireCallContext::uuid();
        $result = $this->commerceWireClient->call(
            operationId: 'commerce.entitlements.check_many',
            payload: [
                'actor_ref' => $normalizedActorRef,
                'beneficiary_ref' => 'school:'.$tenantId,
                'service_contexts' => array_values($serviceContexts),
                'feature_keys' => array_values($featureKeys),
                'include_wallets' => false,
            ],
            context: new WireCallContext(
                operationId: $opId,
                correlationId: $opId,
                scope: [
                    'type' => 'school',
                    'owner' => 'commerce',
                    'id' => $tenantId,
                    'purpose' => $purpose,
                ],
            ),
        );

        if (! $result->ok() || $result->pending() || ! is_array($result->data)) {
            return $deniedAll;
        }

        $features = $result->data['result']['features'] ?? null;
        if (! is_array($features)) {
            return $deniedAll;
        }

        $out = $deniedAll;
        foreach ($featureKeys as $key) {
            $entry = $features[$key] ?? null;
            if (! is_array($entry) || ($entry['outcome'] ?? null) !== 'allow') {
                continue;
            }
            $out[$key] = [
                'allowed' => true,
                'evaluated_attributes' => is_array($entry['evaluated_attributes'] ?? null)
                    ? $entry['evaluated_attributes']
                    : [],
            ];
        }

        return $out;
    }
}

final readonly class EdufyControLlmPort implements LlmPort
{
    public const string AGENT_CODE = 'vaulter_document_assistant';

    public const string AI_AUDIENCE = 'ai';

    public function __construct(
        private WireClient $aiWireClient,
        private VaulterAiTurnAttemptStore $attempts,
        private ActorCredentialProvider $credentials,
        private TurnAttemptIdentity $turnIdentity,
        private string $schoolId,
        private string $actorId,
        private string $serviceContext = 'school_lesson',
        private int $maxPollAttempts = 60,
        private int $pollIntervalMs = 250,
    ) {}

    /**
     * Вычисляет детерминированный SHA-256 полного входа хода (включая ПОЛНЫЕ определения и JSON-схемы
     * инструментов `$tools`, а не только их имена!), чтобы ретрай того же `(tenantId, runId,
     * sourceEventId, turnSeq)` с изменённой схемой инструмента гарантированно отклонялся (Audit A3 #24).
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, array<string, mixed>>  $tools
     */
    public function computeFullInputDigest(array $messages, array $tools, HostProfile $profile): string
    {
        $canonicalPayload = self::canonicalize([
            'tenant_id' => $this->turnIdentity->tenantId,
            'school_id' => $this->schoolId,
            'actor_id' => $this->actorId,
            'service_context' => $this->serviceContext,
            'profile' => $profile->name,
            'revision' => $profile->revision,
            'messages' => $messages,
            'tools' => $tools,
        ]);

        return hash(
            'sha256',
            json_encode($canonicalPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Проксирует LLM-запросы Vaulter-AI в сервис `apps/ai` (`AiCore` + `ControLLM` + `Tariffler`):
     * 1. Вычисляет `$fullInputDigest` и резервирует/проверяет попытку по `TurnAttemptIdentity`
     *    (`$context->tenantId`, `$runId`, `$sourceEventId`, `$turnSeq`), отклоняя конфликт схем/входа.
     * 2. Получает audience-bound `actorCredential` (аудитория `'ai'`) и вызывает `ai.runs.request`
     *    со стабильным `operationId`, точным `payload.request` и `actorCredential` в `WireCallContext`.
     * 3. Читает асинхронный поток событий `ai.runs.events.read` по `task_id` с `actorCredential`
     *    (аудитория `'ai'`) до терминального статуса.
     * 4. Проверяет `HostProfile::exceedsUsageBudget()` и выдаёт `finish` ТОЛЬКО после `completed`!
     * Вызывается ВНЕ локальной SQL-транзакции (P-3: `WireClient::refuseInsideTransaction()`).
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, array<string, mixed>>  $tools
     * @param  Closure(): bool  $cancelled
     * @return iterable<array<string, mixed>>
     */
    public function stream(array $messages, array $tools, HostProfile $profile, Closure $cancelled): iterable
    {
        if ($cancelled()) {
            yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

            return;
        }

        $fullInputDigest = $this->computeFullInputDigest($messages, $tools, $profile);
        $storedAttempt = $this->attempts->reserveOrVerify($this->turnIdentity, $fullInputDigest);
        if (! hash_equals($storedAttempt->inputDigest, $fullInputDigest)) {
            throw new TurnRetryInputConflictException(
                sprintf('Turn retry input digest conflict for %s', $this->turnIdentity->key()),
            );
        }

        $taskId = $storedAttempt->taskId;
        if ($taskId === null) {
            $requestCredential = $this->credentials->forAudience(
                schoolId: $this->schoolId,
                actorId: $this->actorId,
                audience: self::AI_AUDIENCE,
                purpose: 'runs.request',
            );
            if ($requestCredential === '') {
                yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                return;
            }

            $stableOpId = $storedAttempt->operationId;
            $requestContext = new WireCallContext(
                operationId: $stableOpId,
                correlationId: $stableOpId,
                scope: [
                    'type' => 'school',
                    'owner' => 'ai',
                    'id' => $this->schoolId,
                    'purpose' => 'runs.request',
                ],
                actorCredential: $requestCredential,
                reason: 'vaulter_ai_profile:'.$profile->name,
            );

            $startResult = $this->aiWireClient->call(
                operationId: 'ai.runs.request',
                payload: [
                    'request' => [
                        'agent_code' => self::AGENT_CODE,
                        'school_id' => $this->schoolId,
                        'service_context' => $this->serviceContext,
                        'initiated_by' => $this->actorId,
                        'input' => [
                            'run_id' => $this->turnIdentity->runId,
                            'source_event_id' => $this->turnIdentity->sourceEventId,
                            'turn_seq' => $this->turnIdentity->turnSeq,
                            'input_digest' => $fullInputDigest,
                            'profile' => $profile->name,
                            'policy_revision' => $profile->revision,
                            'messages' => $messages,
                            'tools' => $tools,
                            'max_tokens' => $profile->maxTokens,
                            'max_cost_micros' => $profile->maxCostMicros,
                            'input_cost_micros_per_million' => $profile->inputCostMicrosPerMillion,
                            'output_cost_micros_per_million' => $profile->outputCostMicrosPerMillion,
                        ],
                    ],
                ],
                context: $requestContext,
            );

            if (! $startResult->ok() || ! is_array($startResult->data)) {
                $code = match ($startResult->error?->value) {
                    'forbidden', 'rate_limited' => ErrorCode::LimitExceeded,
                    'invalid' => ErrorCode::InvalidInput,
                    default => ErrorCode::TemporarilyUnavailable,
                };
                yield ['type' => 'error', 'code' => $code];

                return;
            }

            $runHandle = $startResult->data['result'] ?? null;
            if (! is_array($runHandle) || ! is_string($runHandle['task_id'] ?? null) || $runHandle['task_id'] === '') {
                yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                return;
            }

            $taskId = $runHandle['task_id'];
            $this->attempts->rememberTaskId($this->turnIdentity, $fullInputDigest, $taskId);
        }

        // Поллинг/чтение событий асинхронного запуска через `ai.runs.events.read` с audience-bound
        // `actorCredential` (`audience: 'ai'`) до достижения терминального статуса!
        $afterSeq = 0;
        $totalInputTokens = 0;
        $totalOutputTokens = 0;

        for ($attempt = 0; $attempt < $this->maxPollAttempts; $attempt++) {
            if ($cancelled()) {
                yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                return;
            }

            $pollCredential = $this->credentials->forAudience(
                schoolId: $this->schoolId,
                actorId: $this->actorId,
                audience: self::AI_AUDIENCE,
                purpose: 'runs.events.read',
            );
            if ($pollCredential === '') {
                yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                return;
            }

            $pollOpId = WireCallContext::uuid();
            $eventsResult = $this->aiWireClient->call(
                operationId: 'ai.runs.events.read',
                payload: [
                    'task_id' => $taskId,
                    'after_seq' => $afterSeq,
                    'limit' => 100,
                ],
                context: new WireCallContext(
                    operationId: $pollOpId,
                    correlationId: $pollOpId,
                    scope: [
                        'type' => 'school',
                        'owner' => 'ai',
                        'id' => $this->schoolId,
                        'purpose' => 'runs.events.read',
                    ],
                    actorCredential: $pollCredential,
                ),
            );

            if (! $eventsResult->ok() || ! is_array($eventsResult->data)) {
                $code = match ($eventsResult->error?->value) {
                    'forbidden', 'rate_limited' => ErrorCode::LimitExceeded,
                    'invalid' => ErrorCode::InvalidInput,
                    default => ErrorCode::TemporarilyUnavailable,
                };
                yield ['type' => 'error', 'code' => $code];

                return;
            }

            $body = $eventsResult->data['result'] ?? null;
            if (! is_array($body)) {
                yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                return;
            }

            $events = is_array($body['events'] ?? null) ? $body['events'] : [];
            foreach ($events as $event) {
                if ($cancelled()) {
                    yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                    return;
                }
                if (! is_array($event) || ! is_string($event['type'] ?? null)) {
                    continue;
                }
                if (isset($event['seq']) && is_int($event['seq']) && $event['seq'] > $afterSeq) {
                    $afterSeq = $event['seq'];
                }

                if ($event['type'] === 'usage') {
                    $in = (int) ($event['inputTokens'] ?? $event['input_tokens'] ?? 0);
                    $out = (int) ($event['outputTokens'] ?? $event['output_tokens'] ?? 0);
                    $totalInputTokens += $in;
                    $totalOutputTokens += $out;
                    yield [
                        'type' => 'usage',
                        'inputTokens' => $in,
                        'outputTokens' => $out,
                    ];

                    if ($profile->exceedsUsageBudget($totalInputTokens, $totalOutputTokens)) {
                        yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                        return;
                    }

                    continue;
                }

                yield $event;
            }

            $runStatus = is_string($body['status'] ?? null) ? strtolower($body['status']) : 'running';
            if ($runStatus === 'completed') {
                yield ['type' => 'finish'];

                return;
            }
            if (in_array($runStatus, ['failed', 'cancelled', 'rejected'], true)) {
                $failureReason = is_string($body['error_code'] ?? null) ? $body['error_code'] : null;
                $code = match ($failureReason) {
                    'budget_exceeded', 'quota_exceeded', 'rate_limited' => ErrorCode::LimitExceeded,
                    'invalid' => ErrorCode::InvalidInput,
                    default => ErrorCode::TemporarilyUnavailable,
                };
                yield ['type' => 'error', 'code' => $code];

                return;
            }

            if ($events === [] && $this->pollIntervalMs > 0) {
                usleep($this->pollIntervalMs * 1000);
            }
        }

        // Запуск не завершился за выделенное окно — НИКОГДА не отправляем ложный `finish`!
        yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonicalize(...), $value);
    }
}

final readonly class TarifflerVaulterAiHostPolicy implements HostPolicy
{
    private const array TEXT_COMMANDS = [
        'text.replace_exact@1',
        'text.insert_block@1',
        'text.delete_block@1',
    ];

    private const array SHEET_COMMANDS = [
        'sheet.fill_formula@1',
    ];

    public function __construct(
        private CommerceEntitlementChecker $entitlements,
        private SignedRateCardPricingReader $rateCards,
        private string $defaultModel = 'edufy/office-assistant-v1',
    ) {}

    public function profile(AiCallContext $context): HostProfile
    {
        $featureKey = $context->profile === 'sheets' ? 'vaulter.ai.sheets' : 'vaulter.ai.documents';
        $decisions = $this->entitlements->checkMany(
            tenantId: $context->tenantId,
            actorRef: $context->effectiveSubject,
            featureKeys: [$featureKey],
            serviceContexts: ['school_lesson'],
            purpose: 'vaulter_ai.entitlement_check',
        );
        $entitlement = $decisions[$featureKey];

        if (! $entitlement['allowed']) {
            // Fail-closed: без активного тарифа Tariffler команды редактирования пусты, бюджет 0.
            return new HostProfile(
                name: $context->profile,
                executor: EdufyResumableOfficeExecutor::KEY,
                providerConnection: 'edufy_aicore_wire',
                commands: [],
                approval: ApprovalMode::Human,
                revision: $context->policyRevision,
                maxTokens: 0,
                maxCostMicros: 0,
                inputCostMicrosPerMillion: 0,
                outputCostMicrosPerMillion: 0,
            );
        }

        $attrs = $entitlement['evaluated_attributes'];
        $defaultCommands = $context->profile === 'sheets' ? self::SHEET_COMMANDS : self::TEXT_COMMANDS;
        $allowedCommands = is_array($attrs['allowed_commands'] ?? null)
            ? array_values(array_intersect($defaultCommands, $attrs['allowed_commands']))
            : $defaultCommands;

        $approval = ($attrs['approval_mode'] ?? 'human') === 'automatic'
            ? ApprovalMode::Automatic
            : ApprovalMode::Human;

        $rateCardSlug = is_string($attrs['rate_card_slug'] ?? null) && $attrs['rate_card_slug'] !== ''
            ? $attrs['rate_card_slug']
            : 'ru-school-standard-2026';
        $model = is_string($attrs['model'] ?? null) && $attrs['model'] !== ''
            ? $attrs['model']
            : $this->defaultModel;

        // Обязательно заполняем обе цены из подписанного ControLLM RateCardSnapshot,
        // чтобы денежная часть HostProfile::exceedsUsageBudget() срабатывала при достаточных токенах!
        $pricing = $this->rateCards->pricingFor($rateCardSlug, $model);

        return new HostProfile(
            name: $context->profile,
            executor: EdufyResumableOfficeExecutor::KEY,
            providerConnection: 'edufy_aicore_wire',
            commands: $allowedCommands,
            approval: $approval,
            revision: $context->policyRevision,
            maxTokens: isset($attrs['max_tokens']) ? (int) $attrs['max_tokens'] : 16_384,
            maxCostMicros: isset($attrs['max_cost_micros']) ? (int) $attrs['max_cost_micros'] : 250_000,
            inputCostMicrosPerMillion: $pricing['input_cost_micros_per_million'],
            outputCostMicrosPerMillion: $pricing['output_cost_micros_per_million'],
        );
    }

    /**
     * Поддерживаются ТОЛЬКО структурированные ресурсы Vaulter, определяемые по доверенному
     * `$resource->resourceType` (`ResourceType::Text` | `ResourceType::Sheet`, НЕ `metadata['document_type']`!).
     * Бинарные PDF, сканы и ресурсы без writeMode/допуска НИКОГДА не получают мутирующих команд.
     *
     * @return list<string>
     */
    public function allowedCommands(AiCallContext $context, ResourceEntry $resource): array
    {
        if ($resource->writeMode === 'read_only') {
            return [];
        }

        // Проверяем доверенный ResourceType из ResourceDirectory и соответствие профилю контекста.
        $expectedFeature = match ($resource->resourceType) {
            ResourceType::Text => 'vaulter.ai.documents',
            ResourceType::Sheet => 'vaulter.ai.sheets',
        };
        $resourceAllowlist = match ($resource->resourceType) {
            ResourceType::Text => self::TEXT_COMMANDS,
            ResourceType::Sheet => self::SHEET_COMMANDS,
        };

        $entitlement = $this->entitlements->checkMany(
            tenantId: $context->tenantId,
            actorRef: $context->effectiveSubject,
            featureKeys: [$expectedFeature],
            serviceContexts: ['school_lesson'],
            purpose: 'vaulter_ai.resource_command_check',
        )[$expectedFeature];

        if (! $entitlement['allowed']) {
            return [];
        }

        $profile = $this->profile($context);

        return array_values(array_intersect($profile->commands, $resourceAllowlist));
    }

    public function allowsCommand(AiCallContext $context, ResourceEntry $resource, string $command): bool
    {
        return in_array($command, $this->allowedCommands($context, $resource), true);
    }
}

/**
 * Возобновляемый исполнитель Vaulter-AI (`executor = 'edufy-controllm'`), регистрируемый в
 * `Vaulter\Ai\Core\Registry\OfficeRegistry::registerLazyExecutor(EdufyResumableOfficeExecutor::KEY, ...)`.
 *
 * Строго повторяет протокол персистирования upstream `AgenToolsOfficeExecutor.php:115-175` (Audit A3 #21):
 * 1. Валидирует profile / revision / executor.
 * 2. Захватывает durable lease через `$this->runs->claimLease($context, $runId, $this->leaseSeconds)`.
 * 3. Сверят/возобновляет незавершённые commit-шаги, потребляет поток `LlmPort::stream()`
 *    (персистируя текстовый вывод/usage через `Runs::recordStep()` и выполняя вызовы инструментов
 *    через `StepCommitCoordinator` / `Office`).
 * 4. Вычисляет терминальное состояние через `RunStateReducer::reduce()` и ПЕРСИСТИРУЕТ его через
 *    `$this->runs->finishRun($context, $runId, $lease, $nextState)` (при `Throwable` вызывает
 *    `$this->runs->releaseLease($context, $runId, $lease, 'reconcile')` и пробрасывает ошибку).
 * 5. Возвращает актуально перечитанный `$this->runs->find($context, $runId) ?? $run`!
 */
final readonly class EdufyResumableOfficeExecutor implements ResumableOfficeExecutor
{
    public const string KEY = 'edufy-controllm';

    private const int DEFAULT_LEASE_SECONDS = 90;

    /** @param Closure(AiCallContext, TurnAttemptIdentity): LlmPort $portFactory */
    public function __construct(
        private Runs $runs,
        private HostPolicy $policy,
        private RunStateReducer $stateReducer,
        private Office $office,
        private StepCommitCoordinator $commits,
        private Closure $portFactory,
        private int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    /** @param array<string, mixed> $payload */
    public function dispatch(AiCallContext $context, array $payload): void
    {
        $profile = $this->policy->profile($context);
        if ($profile->commands === [] && $profile->maxTokens === 0) {
            throw OfficeException::preconditionFailed();
        }

        // Запись запуска в `v_ai_runs` с `input['executor' => self::KEY]` и постановка
        // `Vaulter\Ai\Core\Jobs\ResumeOfficeRun` в очередь `office-agent` выполняются
        // в хост-координаторе `Files\Infrastructure\Vaulter\Ai\OfficeRunDispatcher`.
        $runId = is_string($payload['run_id'] ?? null) ? $payload['run_id'] : '';
        if ($runId !== '') {
            $this->executeRun($context, $runId);
        }
    }

    public function executeRun(AiCallContext $context, string $runId): OfficeRun
    {
        $run = $this->runs->find($context, $runId) ?? throw OfficeException::resourceUnavailable();
        if (in_array($run->state, ['completed', 'rejected', 'cancelled'], true)) {
            return $run;
        }

        $profile = $this->policy->profile($context);
        if (
            ($run->input['profile'] ?? $profile->name) !== $profile->name
            || $run->profileRevision !== $profile->revision
            || ($run->input['executor'] ?? self::KEY) !== self::KEY
        ) {
            throw OfficeException::preconditionFailed();
        }

        $lease = $this->runs->claimLease($context, $runId, $this->leaseSeconds);
        if ($lease === null) {
            return $this->runs->find($context, $runId) ?? $run;
        }

        try {
            // Возобновляем любые ранее начатые durable commit-шаги до обращения к LLM.
            $priorSteps = $this->runs->listSteps($context, $runId);
            foreach ($priorSteps as $step) {
                if ($step->operation === OfficeOperation::Commit && in_array($step->state, ['waiting', 'dispatched'], true)) {
                    $this->commits->resumeStep($context, $runId, $step->stepId);
                }
            }

            $messages = is_array($run->input['messages'] ?? null) ? $run->input['messages'] : [];
            $tools = is_array($run->input['tools'] ?? null) ? $run->input['tools'] : [];
            $turnSeq = isset($run->input['turn_seq']) && is_int($run->input['turn_seq']) && $run->input['turn_seq'] >= 1
                ? $run->input['turn_seq']
                : max(1, count($priorSteps) + 1);

            $turnIdentity = new TurnAttemptIdentity(
                tenantId: $context->tenantId,
                runId: $run->runId,
                sourceEventId: $run->sourceEventId,
                turnSeq: $turnSeq,
            );
            $port = ($this->portFactory)($context, $turnIdentity);

            $assistantText = '';
            $inputTokens = 0;
            $outputTokens = 0;
            $finished = false;
            $executionFailed = false;

            foreach ($port->stream($messages, $tools, $profile, static fn (): bool => false) as $event) {
                $type = $event['type'] ?? null;

                if ($type === 'textDelta' && is_string($event['text'] ?? null)) {
                    $assistantText .= $event['text'];

                    continue;
                }

                if ($type === 'usage') {
                    $in = (int) ($event['inputTokens'] ?? 0);
                    $out = (int) ($event['outputTokens'] ?? 0);
                    $inputTokens += $in;
                    $outputTokens += $out;
                    $this->runs->recordStep(
                        context: $context,
                        runId: $runId,
                        operation: OfficeOperation::Status,
                        state: 'finished',
                        inputTokens: $in,
                        outputTokens: $out,
                    );

                    continue;
                }

                if ($type === 'toolInputComplete' || $type === 'tool_call') {
                    $toolFailed = $this->dispatchToolEvent($context, $runId, $event);
                    if ($toolFailed) {
                        $executionFailed = true;
                    }

                    continue;
                }

                if ($type === 'error') {
                    $executionFailed = true;
                    break;
                }

                if ($type === 'finish') {
                    $finished = true;
                    break;
                }
            }

            if ($assistantText !== '') {
                $this->runs->recordStep(
                    context: $context,
                    runId: $runId,
                    operation: OfficeOperation::Status,
                    state: $executionFailed ? 'failed' : 'finished',
                    compactResult: [
                        'assistant_text' => $assistantText,
                        'input_tokens' => $inputTokens,
                        'output_tokens' => $outputTokens,
                    ],
                );
            }

            $steps = $this->runs->listSteps($context, $runId);
            $nextState = $this->stateReducer->reduce(
                $steps,
                executionFailed: $executionFailed || ! $finished,
            );
            $this->runs->finishRun($context, $runId, $lease, $nextState);

            return $this->runs->find($context, $runId) ?? $run;
        } catch (Throwable $failure) {
            $this->runs->releaseLease($context, $runId, $lease, 'reconcile');

            throw $failure;
        }
    }

    /**
     * @param  array<string, mixed>  $event
     * @return bool true если вызов инструмента завершился ошибкой
     */
    private function dispatchToolEvent(AiCallContext $context, string $runId, array $event): bool
    {
        $toolName = is_string($event['tool'] ?? null) ? $event['tool'] : '';
        $operation = OfficeOperation::fromToolName($toolName);
        if ($operation === null) {
            return true;
        }

        $rawInput = $event['input'] ?? '{}';
        if (is_string($rawInput)) {
            $decoded = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
            $inputArr = is_array($decoded) ? $decoded : [];
        } elseif (is_array($rawInput)) {
            $inputArr = $rawInput;
        } else {
            $inputArr = [];
        }

        $actionKey = is_string($event['providerToolCallId'] ?? null) ? $event['providerToolCallId'] : null;

        if ($operation === OfficeOperation::Commit) {
            $outcome = $this->commits->executeOrResume(
                context: $context,
                runId: $runId,
                resourceId: (string) ($inputArr['resource_id'] ?? ''),
                proposalId: (string) ($inputArr['proposal_id'] ?? ''),
                digest: (string) ($inputArr['digest'] ?? ''),
                preferredCommandId: is_string($inputArr['command_id'] ?? null) ? $inputArr['command_id'] : null,
                executorActionKey: $actionKey,
            );

            return ! $outcome['response']->ok;
        }

        /** @var stdClass $inputObj */
        $inputObj = json_decode(json_encode($inputArr, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $response = $this->office->handle($context, new OfficeRequest(
            version: 1,
            operation: $operation,
            input: $inputObj,
        ));

        $stepState = $response->ok
            ? ($operation === OfficeOperation::Verify ? 'verified' : 'finished')
            : 'failed';
        $this->runs->recordStep(
            context: $context,
            runId: $runId,
            operation: $operation,
            state: $stepState,
            resourceId: is_string($inputArr['resource_id'] ?? null) ? $inputArr['resource_id'] : null,
            proposalId: is_string($inputArr['proposal_id'] ?? null) ? $inputArr['proposal_id'] : null,
            executorActionKey: $actionKey,
            compactResult: $response->toArray(),
            safeError: $response->errorCode?->value,
        );

        return ! $response->ok;
    }
}

/**
 * Per-tenant тарифный декоратор поверх `CollaborationProtocolDriver`.
 *
 * КРИТИЧНО (Audit A2 #37, #38; Audit A3 #20):
 * - Регистрируется РАЗДЕЛЬНО для каждого протокола:
 *   - `yjs` (`HocuspocusCollaborationDriver`) -> `featureKey: 'vaulter.collab.realtime'`
 *   - `univer-sheets` (`WorkbookRoomDriver`)  -> `featureKey: 'vaulter.sheets.realtime'`
 * - Нормализует `$grant->principal->id` в канонический `^user:<uuid>$` через `normalizeActorRef()`
 *   до обращения к `commerce.entitlements.check_many`!
 */
final readonly class TariffGatedCollaborationProtocolDriver implements CollaborationProtocolDriver
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(
        private CollaborationProtocolDriver $inner,
        private CommerceEntitlementChecker $entitlements,
        private string $featureKey,
        private string $serviceContext = 'school_lesson',
    ) {}

    /**
     * Нормализует сырой UUID принципала (`$grant->principal->id`) или строку `user:<uuid>`
     * в строго канонический формат `'user:' . strtolower($uuid)` (`^user:<uuid>$`) для
     * закрытой схемы `commerce.entitlements.check_many` (Audit A3 #20).
     */
    public static function normalizeActorRef(int|string|null $rawPrincipalId): string
    {
        if (! is_string($rawPrincipalId)) {
            throw new InvalidArgumentException('Collaboration principal id must be a UUID string.');
        }

        $trimmed = strtolower(trim($rawPrincipalId));
        $uuid = str_starts_with($trimmed, 'user:') ? substr($trimmed, 5) : $trimmed;
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException('Collaboration principal id is not a valid UUID: '.$rawPrincipalId);
        }

        return 'user:'.$uuid;
    }

    public function protocol(): string
    {
        return $this->inner->protocol();
    }

    public function version(): string
    {
        return $this->inner->version();
    }

    public function supportsState(
        string $documentType,
        string $stateFormat,
        int $schemaVersion,
        bool $hasCheckpoint,
        CollaborationMode $mode,
    ): bool {
        return $this->inner->supportsState($documentType, $stateFormat, $schemaVersion, $hasCheckpoint, $mode);
    }

    public function issueSession(CollaborationGrant $grant): CollaborationSession
    {
        if ($grant->tenant === null || $grant->tenant === '') {
            throw new RuntimeException('Collaboration session requires an active tenant UUID.');
        }

        // Жёсткий потолок TTL токена комнаты <= 300s (инвариант безопасности отзыва прав).
        if ($grant->notAfter > time() + 300) {
            throw new RuntimeException('Collaboration grant TTL exceeds 300 seconds.');
        }

        $canonicalActorRef = self::normalizeActorRef($grant->principal->id);

        $decision = $this->entitlements->checkMany(
            tenantId: (string) $grant->tenant,
            actorRef: $canonicalActorRef,
            featureKeys: [$this->featureKey],
            serviceContexts: [$this->serviceContext],
            purpose: 'vaulter_collab.entitlement_check',
        )[$this->featureKey];

        if (! $decision['allowed']) {
            throw new RuntimeException('Tenant is not entitled to '.$this->featureKey.' (Tariffler fail-closed).');
        }

        return $this->inner->issueSession($grant);
    }
}

/**
 * HTTP middleware для runtime per-tenant гейтирования маршрутов `vaulter-ai` (ОБА: `middleware` и
 * `workspace_middleware`), `vaulter-editor-pro` (review/exchange поверх `vaulter/rich-text` по ключу
 * `vaulter.editor_pro.review`) и `vaulter-sheets`.
 */
final readonly class RequireTenantVaulterFeatureMiddleware
{
    public function __construct(
        private CommerceEntitlementChecker $entitlements,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string ...$featureKeys): Response
    {
        $tenantId = (string) $request->attributes->get('edufy_tenant_uuid', '');
        $actorRef = (string) $request->attributes->get('edufy_actor_ref', '');

        if ($tenantId === '' || $actorRef === '' || $featureKeys === []) {
            return new Response('Tenant entitlement required', Response::HTTP_FORBIDDEN);
        }

        $decisions = $this->entitlements->checkMany(
            tenantId: $tenantId,
            actorRef: $actorRef,
            featureKeys: array_values($featureKeys),
            serviceContexts: ['school_lesson'],
            purpose: 'vaulter.route_entitlement_check',
        );

        foreach ($featureKeys as $key) {
            if (($decisions[$key]['allowed'] ?? false) === true) {
                return $next($request);
            }
        }

        return new Response('Tenant is not entitled to requested Vaulter feature.', Response::HTTP_FORBIDDEN);
    }
}
