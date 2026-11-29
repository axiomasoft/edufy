<?php

declare(strict_types=1);

namespace Files\Application\Ports\Ai {
    use Edufy\Wire\Client\WireResult;
    use SensitiveParameter;

    /**
     * Consumer-port интерфейс модуля `Files` для операций `ai.runs.request` и `ai.runs.events.read`
     * (Audit A5 #18 — регистрируется в `contracts/ai/http/v1/operations.json` `ports[]` вместо
     * конкретного класса `EdufyControLlmPort`, чтобы `tools/bin/contracts check` резолвил интерфейс).
     */
    interface AiRunClientPort
    {
        /**
         * @param  array<string, mixed>  $payload
         */
        public function requestRun(
            string $schoolId,
            string $operationId,
            array $payload,
            #[SensitiveParameter] string $actorCredential,
            string $reason,
        ): WireResult;

        public function readRunEvents(
            string $schoolId,
            string $taskId,
            string $runId,
            int $afterSeq,
            ?string $cursor,
            int $limit,
            #[SensitiveParameter] string $actorCredential,
        ): WireResult;
    }
}

namespace Files\Application\Ports\Identity {
    use Edufy\Wire\Client\WireResult;
    use SensitiveParameter;

    /**
     * Consumer-port интерфейс модуля `Files` для операций `identity.principals.delegate_async_run`
     * (`kind: query` — 0 plaintext секретов в `idt_wire_commands`!) и
     * `identity.principals.revoke_delegation` (Audit A5 #12, #18).
     */
    interface RunDelegationPort
    {
        /**
         * @param  list<string>  $permissions
         * @param  list<string>  $operations
         */
        public function delegateAsyncRun(
            string $schoolId,
            string $runId,
            #[SensitiveParameter] string $liveSchoolSourceCredential,
            int $ttlSeconds,
            array $permissions,
            array $operations,
        ): WireResult;

        public function revokeDelegation(
            string $schoolId,
            string $delegationId,
            string $runId,
            string $reason,
        ): WireResult;
    }
}

namespace Files\Infrastructure\Vaulter\Satellites {
    use Closure;
    use DateTimeImmutable;
    use DateTimeZone;
    use Edufy\Wire\Client\CallContext as WireCallContext;
    use Edufy\Wire\Client\WireClient;
    use Edufy\Wire\Client\WireResult;
    use Files\Application\Ports\Ai\AiRunClientPort;
    use Files\Application\Ports\Identity\RunDelegationPort;
    use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
    use Illuminate\Http\Request;
    use InvalidArgumentException;
    use RuntimeException;
    use SensitiveParameter;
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
    use Vaulter\Ai\Core\Jobs\ResumeOfficeRun;
    use Vaulter\Ai\Core\Operations\RunStateReducer;
    use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
    use Vaulter\Ai\Core\Persistence\Runs;
    use Vaulter\Documents\Contracts\CollaborationProtocolDriver;
    use Vaulter\Documents\Data\Collaboration\CollaborationGrant;
    use Vaulter\Documents\Data\Collaboration\CollaborationMode;
    use Vaulter\Documents\Data\Collaboration\CollaborationSession;

    /**
     * Эталон Спецификации 11 (v6.0 — Audit A2 #34-#38; B2 #35-#36; A3 #19-#21, #24; B3 #19;
     * Audit A4 #13-#18; Audit B4 #11-#12; Audit A5 #10-#18, #24; Audit B5 #7-#8):
     * Реальная интеграция спутников Vaulter (`vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`,
     * `vaulter-sheets`) с `ControLLM` (`apps/ai`), `Identity` (`apps/identity`) и `Tariffler` (`apps/commerce`)
     * в сервисе `apps/files`.
     *
     * Все сигнатуры и инварианты сверены дословно с upstream SPI и Edufy Wire:
     * - `Edufy\Wire\Client\WireClient::call(string $operationId, array $payload, CallContext $context): WireResult`
     *   (именованный аргумент `operationId:`, НЕ `id:`! Ошибка читается из `$result->error`, НЕ `$result->errorCode`!).
     * - Реальные consumer port-интерфейсы (`Files\Application\Ports\Ai\AiRunClientPort` и
     *   `Files\Application\Ports\Identity\RunDelegationPort`, Audit A5 #18).
     * - Долгоживущая ограниченная run-делегация для queued-воркера (Audit A4 #14, B4 #11, A5 #10, #12, #17, B5 #7-#8):
     *   - При HTTP `dispatch()` `OfficeRunDispatcher::dispatch()` (и `EdufyResumableOfficeExecutor::dispatch()`)
     *     РЕАЛЬНО вызывает `FilesRunDelegationCredentialProvider::mintForHttpDispatch()` через `kind: query`
     *     `identity.principals.delegate_async_run` (0 plaintext секретов в `idt_wire_commands`!),
     *     выделяет `turn_seq` и ставит `ResumeOfficeRun` в очередь `office-agent` через `OfficeRunQueueDispatcher`
     *     — НИКОГДА не обходя делегацию и очередь синхронным вызовом `executeRun()` (Audit A5 #11)!
     *   - Клиентское ограничение TTL <= 900s (Audit A5 #10): `mintForHttpDispatch()` обрезает
     *     `$effectiveExpiresAt = min($returnedExpiresAt, $mintedAt->modify('+900 seconds'))`,
     *     а `forRun()` дополнительно отклоняет credential при `$now >= $record->expiresAt || $now >= $record->mintedAt->modify('+900 seconds')`!
     *   - `run_id` явно передаётся в `ai.runs.request` (`input.run_id`) и `ai.runs.events.read` (`payload.run_id`),
     *     чтобы `AiCore` вызывал выделенный `identity.principals.validate_run_delegation` (`kind: query`, без изменения
     *     `identity.principals.validate` v1 — 0 N-1 breaking changes!).
     * - `EdufyControLlmPort` (Audit A4 #15, #17; Audit A5 #13, #14, #15, #16, #24):
     *   - Проверяет `$body['task_id'] === $taskId` на КАЖДОЙ странице `ai.runs.events.read` (`ai.task_id_mismatch`);
     *   - Отклоняет `ContractViolation`, отсутствующий/немассивный `events` напрямую с
     *     `OfficeException::temporarilyUnavailable('ai.malformed_events_payload')`, и отклоняет пустую строку
     *     `next_cursor === ''` с `OfficeException::temporarilyUnavailable('ai.invalid_next_cursor')` (НИКОГДА не приводя `""` к `null`!);
     *   - Персистирует `lastConsumedEventSeq` и `lastUsageEventSeq` в `VaulterAiTurnAttemptStore`, начиная поллинг
     *     после потери lease с `after_seq = $lastConsumedSeq` и пропуская `seq <= $lastConsumedSeq` (0 дублей usage/tool calls!);
     *   - Буферизует события `tool_call` до прихода верифицированного `usage`, отдавая `['type' => 'usage', ...]`
     *     СТРОГО ДО `['type' => 'toolInputComplete', ...]` (1:1 с `LlmPort.php:28`!) и сбрасывая буфер при превышении бюджета;
     *   - Использует реальное имя инструмента upstream `'office_prepare'` (`OfficeOperation::Prepare->toolName()`).
     * - `TarifflerVaulterAiHostPolicy` + `EdufyResumableOfficeExecutor` (Audit A5 #14, #24):
     *   - При временном сбое Wire (`! $result->ok() || $result->pending()`) `TarifflerVaulterAiHostPolicy` бросает
     *     `OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable')` (all-denied `HostProfile`
     *     возвращается ТОЛЬКО при подтверждённом владельцем `outcome === 'deny'`);
     *   - В `executeRun()` временные `OfficeException` (недоступность Commerce или ретраибельный сбой поллинга AI)
     *     освобождают lease через `releaseLease(..., 'reconcile')` и пробрасываются БЕЗ терминального `rejected`
     *     и БЕЗ отзыва run-делегации;
     *   - `executeRun()` проверяет `$profile->exceedsUsageBudget(...)` немедленно при получении `usage` ДО диспетчеризации
     *     любого `toolInputComplete` в `Office` и отказывает fail-closed, если `toolInputComplete` пришёл без `usage`!
     * - Единые ключи фич:
     *     `vaulter.ai.documents`, `vaulter.ai.sheets`, `vaulter.collab.realtime`,
     *     `vaulter.editor_pro.review`, `vaulter.sheets.realtime`.
     */

    /**
     * Зашифрованная запись ограниченной делегации асинхронного AI-запуска (хранится в
     * `files.v_ai_run_delegations`, ключ `(tenant_id, run_id)` — НИКОГДА в `v_ai_runs.input`!).
     */
    final readonly class RunDelegationRecord
    {
        /** @param list<string> $operations */
        public function __construct(
            public string $delegationId,
            public string $tenantId,
            public string $runId,
            public string $schoolId,
            public string $actorId,
            public string $audience,
            public array $operations,
            #[SensitiveParameter] public string $actorCredential,
            public DateTimeImmutable $expiresAt,
            public DateTimeImmutable $mintedAt,
        ) {
            if (
                $delegationId === ''
                || $tenantId === ''
                || $runId === ''
                || $schoolId === ''
                || $actorId === ''
                || $audience === ''
                || $operations === []
                || $actorCredential === ''
            ) {
                throw new InvalidArgumentException('RunDelegationRecord requires non-empty delegation identifiers, operations and credential.');
            }
        }
    }

    /**
     * Хранилище зашифрованных run-делегаций (`files.v_ai_run_delegations`, PK `(tenant_id, run_id)`).
     */
    interface RunDelegationStore
    {
        public function put(RunDelegationRecord $record): void;

        public function find(string $tenantId, string $runId): ?RunDelegationRecord;

        /**
         * Удаляет делегацию и возвращает удалённую запись (для best-effort отзыва в `identity`), либо null.
         */
        public function delete(string $tenantId, string $runId): ?RunDelegationRecord;
    }

    /**
     * Контракт отзыва делегации при терминальном завершении запуска или подтверждённом отзыве entitlement.
     */
    interface RunDelegationRevoker
    {
        public function revokeForRun(string $tenantId, string $runId, string $schoolId, string $reason): void;
    }

    /**
     * Поставщик audience-bound `actor_credential`, привязанного к конкретному асинхронному запуску `runId`
     * (Audit A4 #14, B4 #11, A5 #10: queued-воркер НИКОГДА не вызывает live-session `identity.principals.exchange`!).
     */
    interface ActorCredentialProvider
    {
        public function forRun(
            string $tenantId,
            string $runId,
            string $schoolId,
            string $actorId,
            string $audience,
            string $operation,
        ): string;
    }

    /**
     * Очередь постановки фонового возобновления запуска (`ResumeOfficeRun` на очередь `office-agent`).
     */
    interface OfficeRunQueueDispatcher
    {
        public function enqueueResume(string $tenantId, string $runId): void;
    }

    final readonly class LaravelOfficeRunQueueDispatcher implements OfficeRunQueueDispatcher
    {
        public function __construct(
            private BusDispatcher $bus,
        ) {}

        public function enqueueResume(string $tenantId, string $runId): void
        {
            $this->bus->dispatch(new ResumeOfficeRun($tenantId, $runId));
        }
    }

    /**
     * Реализация `ActorCredentialProvider` + `RunDelegationRevoker` + `RunDelegationPort` поверх
     * `RunDelegationStore` (`files.v_ai_run_delegations`) и Wire-операций
     * `identity.principals.{delegate_async_run (kind=query),revoke_delegation (kind=command)}`.
     */
    final readonly class FilesRunDelegationCredentialProvider implements ActorCredentialProvider, RunDelegationPort, RunDelegationRevoker
    {
        public const int MAX_TTL_SECONDS = 900;

        /** @var list<string> */
        public const array DEFAULT_PERMISSIONS = ['app.vaulter.ai.use'];

        /** @var list<string> */
        public const array DEFAULT_OPERATIONS = [
            'ai.runs.request',
            'ai.runs.read',
            'ai.runs.events.read',
        ];

        /** @param (Closure(): DateTimeImmutable)|null $nowProvider */
        public function __construct(
            private RunDelegationStore $store,
            private WireClient $identityWireClient,
            private ?Closure $nowProvider = null,
        ) {}

        /**
         * @param  list<string>  $permissions
         * @param  list<string>  $operations
         */
        public function delegateAsyncRun(
            string $schoolId,
            string $runId,
            #[SensitiveParameter] string $liveSchoolSourceCredential,
            int $ttlSeconds,
            array $permissions,
            array $operations,
        ): WireResult {
            $opId = WireCallContext::uuid();

            return $this->identityWireClient->call(
                operationId: 'identity.principals.delegate_async_run',
                payload: [
                    'audience' => EdufyControLlmPort::AI_AUDIENCE,
                    'school_id' => $schoolId,
                    'run_id' => $runId,
                    'permissions' => array_values($permissions),
                    'operations' => array_values($operations),
                    'ttl_seconds' => $ttlSeconds,
                ],
                context: new WireCallContext(
                    operationId: $opId,
                    correlationId: $opId,
                    scope: [
                        'type' => 'school',
                        'owner' => 'identity',
                        'id' => $schoolId,
                        'purpose' => 'principals.delegate_async_run',
                    ],
                    actorCredential: $liveSchoolSourceCredential,
                    reason: 'vaulter_ai_office_run_dispatch',
                ),
            );
        }

        public function revokeDelegation(
            string $schoolId,
            string $delegationId,
            string $runId,
            string $reason,
        ): WireResult {
            $opId = WireCallContext::uuid();

            return $this->identityWireClient->call(
                operationId: 'identity.principals.revoke_delegation',
                payload: [
                    'delegation_id' => $delegationId,
                    'run_id' => $runId,
                    'reason' => $reason,
                ],
                context: new WireCallContext(
                    operationId: $opId,
                    correlationId: $opId,
                    scope: [
                        'type' => 'school',
                        'owner' => 'identity',
                        'id' => $schoolId,
                        'purpose' => 'principals.revoke_delegation',
                    ],
                    reason: $reason,
                ),
            );
        }

        /**
         * Вызывается СТРОГО в момент HTTP `dispatch()`, пока присутствует живой `school_source`
         * `actorCredential` пользователя. Выпускает ограниченную run-делегацию через `kind: query`
         * `identity.principals.delegate_async_run`, жёстко обрезает TTL до `<= 900s` на клиентской
         * стороне (Audit A5 #10!) и сохраняет запись зашифрованной в `RunDelegationStore`.
         *
         * @param  list<string>  $permissions
         * @param  list<string>  $operations
         */
        public function mintForHttpDispatch(
            string $tenantId,
            string $runId,
            string $schoolId,
            string $actorId,
            #[SensitiveParameter] string $liveSchoolSourceCredential,
            int $ttlSeconds = self::MAX_TTL_SECONDS,
            array $permissions = self::DEFAULT_PERMISSIONS,
            array $operations = self::DEFAULT_OPERATIONS,
        ): RunDelegationRecord {
            if ($liveSchoolSourceCredential === '' || $ttlSeconds < 30 || $ttlSeconds > self::MAX_TTL_SECONDS) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_invalid');
            }

            $mintedAt = $this->nowUtc();
            $result = $this->delegateAsyncRun(
                schoolId: $schoolId,
                runId: $runId,
                liveSchoolSourceCredential: $liveSchoolSourceCredential,
                ttlSeconds: $ttlSeconds,
                permissions: $permissions,
                operations: $operations,
            );

            if (! $result->ok() || $result->pending() || ! is_array($result->data)) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_failed');
            }

            $body = $result->data['result'] ?? null;
            if (
                ! is_array($body)
                || ! is_string($body['delegation_id'] ?? null)
                || ! is_string($body['actor_credential'] ?? null)
                || ! is_string($body['expires_at'] ?? null)
                || ($body['credential_type'] ?? null) !== 'async_run_delegation'
                || ($body['audience'] ?? null) !== EdufyControLlmPort::AI_AUDIENCE
                || ($body['school_id'] ?? null) !== $schoolId
                || ($body['run_id'] ?? null) !== $runId
                || ($body['account_id'] ?? null) !== $actorId
                || ! is_array($body['operations'] ?? null)
            ) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_malformed');
            }

            $grantedOperations = [];
            foreach ($body['operations'] as $op) {
                if (is_string($op) && $op !== '') {
                    $grantedOperations[] = $op;
                }
            }
            if ($grantedOperations === []) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_malformed');
            }

            try {
                $returnedExpiresAt = (new DateTimeImmutable($body['expires_at']))->setTimezone(new DateTimeZone('UTC'));
            } catch (Throwable) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_malformed');
            }

            if ($returnedExpiresAt <= $mintedAt) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_mint_expired');
            }

            // КРИТИЧНО (Audit A5 #10): клиентский жёсткий потолок TTL <= 900s!
            // Даже если Identity вернула более долгий `expires_at` (напр. +3600s), мы обрезаем его до
            // `min($returnedExpiresAt, $mintedAt + min($ttlSeconds, 900))`.
            $boundedSeconds = min($ttlSeconds, self::MAX_TTL_SECONDS);
            $maxAllowedExpiresAt = $mintedAt->modify('+'.$boundedSeconds.' seconds');
            $effectiveExpiresAt = $returnedExpiresAt < $maxAllowedExpiresAt
                ? $returnedExpiresAt
                : $maxAllowedExpiresAt;

            $record = new RunDelegationRecord(
                delegationId: $body['delegation_id'],
                tenantId: $tenantId,
                runId: $runId,
                schoolId: $schoolId,
                actorId: $actorId,
                audience: EdufyControLlmPort::AI_AUDIENCE,
                operations: $grantedOperations,
                actorCredential: $body['actor_credential'],
                expiresAt: $effectiveExpiresAt,
                mintedAt: $mintedAt,
            );

            $this->store->put($record);

            return $record;
        }

        /**
         * Вызывается queued-воркером (`ResumeOfficeRun` / `EdufyControLlmPort`) — НИКОГДА не обращается
         * к live-session `identity.principals.exchange`! При отсутствии, истечении (`$now >= expiresAt`
         * ИЛИ `$now >= mintedAt + 900s`!) или несовпадении tenant/run/school/actor/audience/operation
         * отказывает fail-closed.
         */
        public function forRun(
            string $tenantId,
            string $runId,
            string $schoolId,
            string $actorId,
            string $audience,
            string $operation,
        ): string {
            $record = $this->store->find($tenantId, $runId);
            if ($record === null) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
            }

            $now = $this->nowUtc();
            $hardDeadline = $record->mintedAt->setTimezone(new DateTimeZone('UTC'))
                ->modify('+'.self::MAX_TTL_SECONDS.' seconds');
            $recordExpiresAt = $record->expiresAt->setTimezone(new DateTimeZone('UTC'));

            if (
                $record->tenantId !== $tenantId
                || $record->runId !== $runId
                || $record->schoolId !== $schoolId
                || $record->actorId !== $actorId
                || $record->audience !== $audience
                || ! in_array($operation, $record->operations, true)
                || $record->actorCredential === ''
                || $now >= $recordExpiresAt
                || $now >= $hardDeadline
            ) {
                throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
            }

            return $record->actorCredential;
        }

        public function revokeForRun(string $tenantId, string $runId, string $schoolId, string $reason): void
        {
            $deleted = $this->store->delete($tenantId, $runId);
            if ($deleted === null) {
                return;
            }

            try {
                $this->revokeDelegation(
                    schoolId: $schoolId,
                    delegationId: $deleted->delegationId,
                    runId: $runId,
                    reason: $reason,
                );
            } catch (Throwable) {
                // Локальная зашифрованная делегация уже удалена; best-effort отзыв в Identity не блокирует завершение run.
            }
        }

        private function nowUtc(): DateTimeImmutable
        {
            return $this->nowProvider !== null
                ? ($this->nowProvider)()->setTimezone(new DateTimeZone('UTC'))
                : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
    }

    /**
     * HTTP-координатор запуска Vaulter-AI (Audit A5 #11):
     * 1. Проверяет активный тариф `HostPolicy::profile($context)` (fail-closed при отзыве/недоступности).
     * 2. РЕАЛЬНО выпускает ограниченную run-делегацию через `FilesRunDelegationCredentialProvider::mintForHttpDispatch()`
     *    (сохраняя её зашифрованной в `files.v_ai_run_delegations`, НЕ в `v_ai_runs.input`!).
     * 3. Выделяет и персистирует явный `turn_seq` через `VaulterAiTurnAttemptStore::allocateOrGetTurnSeq()`.
     * 4. Ставит `ResumeOfficeRun($context->tenantId, $run->runId)` в очередь `office-agent`
     *    через `OfficeRunQueueDispatcher::enqueueResume()` — НИКОГДА не вызывает `executeRun()` синхронно!
     */
    final readonly class OfficeRunDispatcher
    {
        public function __construct(
            private HostPolicy $policy,
            private FilesRunDelegationCredentialProvider $delegationProvider,
            private VaulterAiTurnAttemptStore $turnAttempts,
            private OfficeRunQueueDispatcher $queueDispatcher,
        ) {}

        /**
         * @return array{delegation_id: string, turn_seq: int, queued: true}
         */
        public function dispatch(
            AiCallContext $context,
            OfficeRun $run,
            #[SensitiveParameter] string $liveSchoolSourceCredential,
            int $ttlSeconds = FilesRunDelegationCredentialProvider::MAX_TTL_SECONDS,
        ): array {
            $profile = $this->policy->profile($context);
            if (EdufyResumableOfficeExecutor::isRevokedEntitlement($profile)) {
                throw OfficeException::preconditionFailed('vaulter_ai.entitlement_revoked');
            }

            if ($run->tenantId !== $context->tenantId || $run->runId === '' || $run->sourceEventId === '') {
                throw OfficeException::invalidInput('vaulter_ai.invalid_run_for_dispatch');
            }

            $schoolId = is_string($context->attributes['school_id'] ?? null) && $context->attributes['school_id'] !== ''
                ? $context->attributes['school_id']
                : $context->tenantId;
            $actorId = self::extractActorUuid($context->effectiveSubject);

            $record = $this->delegationProvider->mintForHttpDispatch(
                tenantId: $context->tenantId,
                runId: $run->runId,
                schoolId: $schoolId,
                actorId: $actorId,
                liveSchoolSourceCredential: $liveSchoolSourceCredential,
                ttlSeconds: $ttlSeconds,
            );

            try {
                $turnSeq = $this->turnAttempts->allocateOrGetTurnSeq(
                    tenantId: $context->tenantId,
                    runId: $run->runId,
                    sourceEventId: $run->sourceEventId,
                );
                $this->queueDispatcher->enqueueResume($context->tenantId, $run->runId);
            } catch (Throwable $failure) {
                $this->delegationProvider->revokeForRun($context->tenantId, $run->runId, $schoolId, 'dispatch_failed');

                throw $failure;
            }

            return [
                'delegation_id' => $record->delegationId,
                'turn_seq' => $turnSeq,
                'queued' => true,
            ];
        }

        public static function extractActorUuid(string $effectiveSubject): string
        {
            $trimmed = trim($effectiveSubject);

            return str_starts_with(strtolower($trimmed), 'user:')
                ? substr($trimmed, 5)
                : $trimmed;
        }
    }

    /**
     * Опциональный контракт продления durable lease во время длинного стрима `EdufyResumableOfficeExecutor`.
     */
    interface RunLeaseRenewer
    {
        public function renew(AiCallContext $context, string $runId, string $leaseToken, int $leaseSeconds): bool;
    }

    /**
     * Каноническая идентичность попытки одного хода Vaulter-AI, жёстко привязанная к порождающему
     * запуску (`tenantId`, `runId`, `sourceEventId`, `turnSeq`).
     * Два независимых запуска с одинаковым текстом промпта имеют разные `(runId, sourceEventId)`
     * и НИКОГДА не переиспользуют чужой `operationId`/`task_id` (Audit A3 #24, A4 #15).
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
            public int $lastConsumedEventSeq = 0,
            public int $lastUsageEventSeq = 0,
            public int $recordedInputTokens = 0,
            public int $recordedOutputTokens = 0,
        ) {}
    }

    final class TurnRetryInputConflictException extends RuntimeException {}

    /**
     * Хранилище попыток ходов Vaulter-AI (Audit A3 #24, Audit A4 #15, Audit A5 #15):
     * - персистирует явный монотонный `turn_seq` через `allocateOrGetTurnSeq()` ДО стрима и ДО записи
     *   любых `usage`/status шагов (НИКОГДА не выводится из `count($priorSteps) + 1`!);
     * - индексируется СТРОГО по `TurnAttemptIdentity(tenantId, runId, sourceEventId, turnSeq)` и
     *   отдельно сохраняет/проверяет `$fullInputDigest` (включая полные определения/схемы инструментов
     *   и все бюджетные/тарифные ограничения `HostProfile`);
     * - персистирует монотонный курсор `lastConsumedEventSeq` (и `lastUsageEventSeq` / учтённые токены),
     *   чтобы возобновление после потери lease начиналось с `after_seq = $lastConsumedEventSeq` и
     *   НИКОГДА не дублировало usage-шаги или уже выполненные вызовы инструментов (Audit A5 #15)!
     */
    interface VaulterAiTurnAttemptStore
    {
        /**
         * Идемпотентно возвращает уже выделенный явный `turn_seq >= 1` для `(tenantId, runId, sourceEventId)`
         * либо атомарно выделяет и персистирует следующий монотонный `turn_seq` ДО начала стрима/записи шагов.
         */
        public function allocateOrGetTurnSeq(string $tenantId, string $runId, string $sourceEventId): int;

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

        /**
         * Монотонно продвигает курсор потреблённых событий `lastConsumedEventSeq` и учтённого `usage`
         * (`lastUsageEventSeq`, `recordedInputTokens`, `recordedOutputTokens`) для идемпотентного возобновления
         * после потери lease (Audit A5 #15).
         *
         * @throws TurnRetryInputConflictException
         */
        public function advanceConsumedEventSeq(
            TurnAttemptIdentity $identity,
            string $fullInputDigest,
            string $taskId,
            int $lastConsumedEventSeq,
            int $lastUsageEventSeq = 0,
            int $recordedInputTokens = 0,
            int $recordedOutputTokens = 0,
        ): void;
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
     * Общий клиент проверки прав тенанта через `commerce.entitlements.check_many`.
     *
     * КРИТИЧНО (Audit A5 #14):
     * - При `$throwOnUnavailable === true` (используется в `TarifflerVaulterAiHostPolicy` и
     *   `RequireTenantVaulterFeatureMiddleware`) временный сбой Wire (`! $result->ok() || $result->pending()`)
     *   или некорректная структура ответа бросает `OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable')`,
     *   различая временную недоступность владельца и подтверждённый `outcome === 'deny'`!
     */
    final readonly class CommerceEntitlementChecker
    {
        public function __construct(
            private WireClient $commerceWireClient,
        ) {}

        /**
         * @param  list<string>  $featureKeys
         * @param  list<string>  $serviceContexts
         * @return array<string, array{allowed: bool, outcome: 'allow'|'deny', evaluated_attributes: array<string, mixed>}>
         */
        public function checkMany(
            string $tenantId,
            string $actorRef,
            array $featureKeys,
            array $serviceContexts = ['school_lesson'],
            string $purpose = 'entitlements.check_many',
            bool $throwOnUnavailable = false,
        ): array {
            $deniedAll = [];
            foreach ($featureKeys as $key) {
                $deniedAll[$key] = ['allowed' => false, 'outcome' => 'deny', 'evaluated_attributes' => []];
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
                if ($throwOnUnavailable) {
                    throw OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable');
                }

                return $deniedAll;
            }

            $features = $result->data['result']['features'] ?? null;
            if (! is_array($features)) {
                if ($throwOnUnavailable) {
                    throw OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable');
                }

                return $deniedAll;
            }

            $out = $deniedAll;
            foreach ($featureKeys as $key) {
                $entry = $features[$key] ?? null;
                $outcome = is_array($entry) ? ($entry['outcome'] ?? null) : null;
                if ($outcome !== 'allow' && $outcome !== 'deny') {
                    if ($throwOnUnavailable) {
                        throw OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable');
                    }

                    continue;
                }
                if ($outcome === 'deny') {
                    $out[$key] = [
                        'allowed' => false,
                        'outcome' => 'deny',
                        'evaluated_attributes' => is_array($entry['evaluated_attributes'] ?? null)
                            ? $entry['evaluated_attributes']
                            : [],
                    ];

                    continue;
                }
                $out[$key] = [
                    'allowed' => true,
                    'outcome' => 'allow',
                    'evaluated_attributes' => is_array($entry['evaluated_attributes'] ?? null)
                        ? $entry['evaluated_attributes']
                        : [],
                ];
            }

            return $out;
        }
    }

    final readonly class EdufyControLlmPort implements AiRunClientPort, LlmPort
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
            private bool $emitServiceContext = false,
            private int $maxPollAttempts = 60,
            private int $pollIntervalMs = 250,
            private int $maxPagesPerPoll = 100,
        ) {}

        /**
         * @param  array<string, mixed>  $payload
         */
        public function requestRun(
            string $schoolId,
            string $operationId,
            array $payload,
            #[SensitiveParameter] string $actorCredential,
            string $reason,
        ): WireResult {
            $requestContext = new WireCallContext(
                operationId: $operationId,
                correlationId: $operationId,
                scope: [
                    'type' => 'school',
                    'owner' => 'ai',
                    'id' => $schoolId,
                    'purpose' => 'runs.request',
                ],
                actorCredential: $actorCredential,
                reason: $reason,
            );

            return $this->aiWireClient->call(
                operationId: 'ai.runs.request',
                payload: $payload,
                context: $requestContext,
            );
        }

        public function readRunEvents(
            string $schoolId,
            string $taskId,
            string $runId,
            int $afterSeq,
            ?string $cursor,
            int $limit,
            #[SensitiveParameter] string $actorCredential,
        ): WireResult {
            $pollOpId = WireCallContext::uuid();

            return $this->aiWireClient->call(
                operationId: 'ai.runs.events.read',
                payload: [
                    'task_id' => $taskId,
                    'run_id' => $runId,
                    'after_seq' => $afterSeq,
                    'cursor' => $cursor,
                    'limit' => $limit,
                ],
                context: new WireCallContext(
                    operationId: $pollOpId,
                    correlationId: $pollOpId,
                    scope: [
                        'type' => 'school',
                        'owner' => 'ai',
                        'id' => $schoolId,
                        'purpose' => 'runs.events.read',
                    ],
                    actorCredential: $actorCredential,
                ),
            );
        }

        /**
         * Вычисляет детерминированный SHA-256 полного входа хода (Audit A3 #24, Audit A4 #15):
         * ОБЯЗАТЕЛЬНО включает полные определения/схемы `$tools`, `messages`, `profileName`, `profileRevision`,
         * `executor`, а также ВСЕ бюджетные/ценовые ограничения `HostProfile` (`maxTokens`, `maxCostMicros`,
         * `inputCostMicrosPerMillion`, `outputCostMicrosPerMillion`), чтобы изменение лимита расходов на ретрае
         * гарантированно меняло digest и отклонялось как конфликт!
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
                'emit_service_context' => $this->emitServiceContext,
                'profile' => $profile->name,
                'revision' => $profile->revision,
                'executor' => $profile->executor,
                'max_tokens' => $profile->maxTokens,
                'max_cost_micros' => $profile->maxCostMicros,
                'input_cost_micros_per_million' => $profile->inputCostMicrosPerMillion,
                'output_cost_micros_per_million' => $profile->outputCostMicrosPerMillion,
                'messages' => $messages,
                'tools' => $tools,
            ]);

            return hash(
                'sha256',
                json_encode($canonicalPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            );
        }

        /**
         * Формирует payload для `ai.runs.request` (Audit A4 #13 + B4 #12 + A5 #10):
         * - Всегда передаёт `input.run_id` для recipient-side валидации run-делегации (`validate_run_delegation`).
         * - При `$emitServiceContext === false` (дефолт в P3.5) опускает `request.service_context`,
         *   чтобы базовый payload 100% проходил живую закрытую `contracts/ai/http/v1/runs.request.request.schema.json`.
         * - При `$emitServiceContext === true` (включается в P6.3 после расширения схемы владельцем `ai`)
         *   добавляет `'service_context' => $this->serviceContext` (100% валидный по `ai_runs_v1_extensions.json`).
         *
         * @param  list<array<string, mixed>>  $messages
         * @param  array<string, array<string, mixed>>  $tools
         * @return array{request: array<string, mixed>}
         */
        public function buildRunRequestPayload(
            array $messages,
            array $tools,
            HostProfile $profile,
            string $fullInputDigest,
        ): array {
            $request = [
                'agent_code' => self::AGENT_CODE,
                'school_id' => $this->schoolId,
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
            ];

            if ($this->emitServiceContext) {
                $request['service_context'] = $this->serviceContext;
            }

            return ['request' => $request];
        }

        /**
         * Проксирует LLM-запросы Vaulter-AI в сервис `apps/ai` (`AiCore` + `ControLLM` + `Tariffler`):
         * 1. Вычисляет `$fullInputDigest` (включая все бюджеты/цены `HostProfile`) и резервирует/проверяет
         *    попытку по `TurnAttemptIdentity(tenantId, runId, sourceEventId, turnSeq)`.
         * 2. Получает run-bound `actorCredential` через `ActorCredentialProvider::forRun(...)` для
         *    `'ai.runs.request'` (с клиентским потолком TTL <= 900s!) и вызывает `requestRun()`.
         * 3. Читает асинхронный поток событий `readRunEvents()` (передавая `run_id` и `after_seq = $lastConsumedSeq`)
         *    с полной проверкой на КАЖДОЙ странице:
         *    - `ContractViolation` / отсутствующий или немассивный `events` -> `OfficeException::temporarilyUnavailable('ai.malformed_events_payload')`;
         *    - `$body['task_id'] !== $taskId` -> `OfficeException::temporarilyUnavailable('ai.task_id_mismatch')`;
         *    - `next_cursor === ''` (или не string/null) -> `OfficeException::temporarilyUnavailable('ai.invalid_next_cursor')`;
         *    - временный сбой Wire -> `OfficeException::temporarilyUnavailable('ai.events_poll_unavailable')` (сохраняет run retryable!).
         * 4. Идемпотентно пропускает события с `seq <= $lastConsumedSeq` и буферизует `tool_call` до прихода
         *    верифицированного `usage`, выдавая `['type' => 'usage', ...]` СТРОГО ДО `['type' => 'toolInputComplete', ...]`
         *    (1:1 с `LlmPort.php:28`!) и проверяя `$profile->exceedsUsageBudget()` до отдачи инструментов!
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
                $requestCredential = $this->credentials->forRun(
                    tenantId: $this->turnIdentity->tenantId,
                    runId: $this->turnIdentity->runId,
                    schoolId: $this->schoolId,
                    actorId: $this->actorId,
                    audience: self::AI_AUDIENCE,
                    operation: 'ai.runs.request',
                );
                if ($requestCredential === '') {
                    throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
                }

                $startResult = $this->requestRun(
                    schoolId: $this->schoolId,
                    operationId: $storedAttempt->operationId,
                    payload: $this->buildRunRequestPayload($messages, $tools, $profile, $fullInputDigest),
                    actorCredential: $requestCredential,
                    reason: 'vaulter_ai_profile:'.$profile->name,
                );

                if ($startResult->error?->value === 'contract_violation') {
                    throw OfficeException::temporarilyUnavailable('ai.malformed_start_payload');
                }

                if (! $startResult->ok()) {
                    if ($startResult->error?->value === 'forbidden') {
                        yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                        return;
                    }
                    if ($startResult->error?->value === 'invalid') {
                        yield ['type' => 'error', 'code' => ErrorCode::InvalidInput];

                        return;
                    }

                    throw OfficeException::temporarilyUnavailable('ai.runs_request_unavailable');
                }

                if (! is_array($startResult->data)) {
                    throw OfficeException::temporarilyUnavailable('ai.malformed_start_payload');
                }

                $runHandle = $startResult->data['result'] ?? null;
                if (! is_array($runHandle) || ! is_string($runHandle['task_id'] ?? null) || $runHandle['task_id'] === '') {
                    throw OfficeException::temporarilyUnavailable('ai.malformed_start_payload');
                }

                $taskId = $runHandle['task_id'];
                $this->attempts->rememberTaskId($this->turnIdentity, $fullInputDigest, $taskId);
            }

            // Поллинг + строгая пагинация `next_cursor` + durable `lastConsumedEventSeq` (Audit A4 #17, A5 #13, #15, #24).
            $lastConsumedSeq = max(0, $storedAttempt->lastConsumedEventSeq);
            $lastUsageEventSeq = max(0, $storedAttempt->lastUsageEventSeq);
            $totalInputTokens = max(0, $storedAttempt->recordedInputTokens);
            $totalOutputTokens = max(0, $storedAttempt->recordedOutputTokens);
            $usageReceived = $lastUsageEventSeq > 0;
            $afterSeq = $lastConsumedSeq;
            /** @var list<array{seq: int, tool: string, input: string, providerToolCallId: ?string}> $bufferedTools */
            $bufferedTools = [];

            for ($attempt = 0; $attempt < $this->maxPollAttempts; $attempt++) {
                $cursor = null;
                $pagesRead = 0;
                $sawAnyEventInPoll = false;
                $runStatus = 'running';
                $failureReason = null;
                $failedEventRetryable = false;

                do {
                    if ($pagesRead >= $this->maxPagesPerPoll) {
                        throw OfficeException::temporarilyUnavailable('ai.events_pagination_limit_exceeded');
                    }
                    $pagesRead++;

                    if ($cancelled()) {
                        yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                        return;
                    }

                    $pollCredential = $this->credentials->forRun(
                        tenantId: $this->turnIdentity->tenantId,
                        runId: $this->turnIdentity->runId,
                        schoolId: $this->schoolId,
                        actorId: $this->actorId,
                        audience: self::AI_AUDIENCE,
                        operation: 'ai.runs.events.read',
                    );
                    if ($pollCredential === '') {
                        throw OfficeException::authenticationRequired('vaulter_ai.delegation_unavailable');
                    }

                    $eventsResult = $this->readRunEvents(
                        schoolId: $this->schoolId,
                        taskId: $taskId,
                        runId: $this->turnIdentity->runId,
                        afterSeq: $afterSeq,
                        cursor: $cursor,
                        limit: 100,
                        actorCredential: $pollCredential,
                    );

                    // КРИТИЧНО (Audit A5 #13): нарушение схемы ответа (вкл. отсутствующий `events` или `next_cursor: ""`)
                    // бросает `ai.malformed_events_payload` напрямую, НИКОГДА не маскируясь в общий Wire error!
                    if ($eventsResult->error?->value === 'contract_violation') {
                        throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                    }

                    if (! $eventsResult->ok() || $eventsResult->pending()) {
                        if ($eventsResult->error?->value === 'forbidden') {
                            yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                            return;
                        }
                        if ($eventsResult->error?->value === 'invalid') {
                            yield ['type' => 'error', 'code' => ErrorCode::InvalidInput];

                            return;
                        }

                        // Временная ошибка поллинга AI сохраняет run retryable (Audit A5 #14)!
                        throw OfficeException::temporarilyUnavailable('ai.events_poll_unavailable');
                    }

                    if (! is_array($eventsResult->data)) {
                        throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                    }

                    $body = $eventsResult->data['result'] ?? null;
                    if (! is_array($body)) {
                        throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                    }

                    // КРИТИЧНО (Audit A5 #13): проверка `task_id` на КАЖДОЙ странице!
                    if (($body['task_id'] ?? null) !== $taskId) {
                        throw OfficeException::temporarilyUnavailable('ai.task_id_mismatch');
                    }

                    // Fail-closed: ключ `events` обязан присутствовать и быть массивом (НИКАКОГО fallback `?? []`!).
                    if (! array_key_exists('events', $body) || ! is_array($body['events'])) {
                        throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                    }

                    // КРИТИЧНО (Audit A5 #13): `next_cursor` обязан быть `null` либо непустой строкой; `""` ОТКЛОНЯЕТСЯ!
                    if (! array_key_exists('next_cursor', $body)) {
                        throw OfficeException::temporarilyUnavailable('ai.invalid_next_cursor');
                    }
                    $rawNextCursor = $body['next_cursor'];
                    if ($rawNextCursor !== null && (! is_string($rawNextCursor) || $rawNextCursor === '')) {
                        throw OfficeException::temporarilyUnavailable('ai.invalid_next_cursor');
                    }
                    if ($rawNextCursor !== null && $rawNextCursor === $cursor) {
                        throw OfficeException::temporarilyUnavailable('ai.invalid_next_cursor');
                    }
                    $nextCursor = $rawNextCursor;

                    foreach ($body['events'] as $event) {
                        if ($cancelled()) {
                            yield ['type' => 'error', 'code' => ErrorCode::TemporarilyUnavailable];

                            return;
                        }
                        if (
                            ! is_array($event)
                            || ! is_string($event['type'] ?? null)
                            || ! is_int($event['seq'] ?? null)
                            || $event['seq'] < 1
                        ) {
                            throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                        }

                        $eventSeq = $event['seq'];
                        if ($eventSeq <= $lastConsumedSeq) {
                            // Идемпотентная дедупликация событий при возобновлении после потери lease (Audit A5 #15).
                            continue;
                        }

                        $sawAnyEventInPoll = true;
                        if ($eventSeq > $afterSeq) {
                            $afterSeq = $eventSeq;
                        }

                        $eventType = $event['type'];

                        if ($eventType === 'usage') {
                            $in = $event['input_tokens'] ?? $event['inputTokens'] ?? null;
                            $out = $event['output_tokens'] ?? $event['outputTokens'] ?? null;
                            $verified = $event['verified'] ?? false;
                            if (
                                ! is_int($in)
                                || $in < 0
                                || ! is_int($out)
                                || $out < 0
                                || $verified !== true
                            ) {
                                throw OfficeException::temporarilyUnavailable('ai.malformed_usage_event');
                            }

                            if ($eventSeq > $lastUsageEventSeq) {
                                $usageReceived = true;
                                $totalInputTokens += $in;
                                $totalOutputTokens += $out;
                                $lastUsageEventSeq = $eventSeq;

                                // КРИТИЧНО (Audit A5 #24, LlmPort.php:28): `usage` ВСЕГДА отдаётся ДО любых
                                // `toolInputComplete` и проверяется по бюджету ДО выполнения инструментов!
                                yield [
                                    'type' => 'usage',
                                    'inputTokens' => $in,
                                    'outputTokens' => $out,
                                ];

                                if ($bufferedTools === []) {
                                    $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                                }
                                $this->attempts->advanceConsumedEventSeq(
                                    identity: $this->turnIdentity,
                                    fullInputDigest: $fullInputDigest,
                                    taskId: $taskId,
                                    lastConsumedEventSeq: $lastConsumedSeq,
                                    lastUsageEventSeq: $lastUsageEventSeq,
                                    recordedInputTokens: $totalInputTokens,
                                    recordedOutputTokens: $totalOutputTokens,
                                );
                            } else {
                                $usageReceived = true;
                            }

                            if ($profile->exceedsUsageBudget($totalInputTokens, $totalOutputTokens)) {
                                $bufferedTools = [];
                                yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                                return;
                            }

                            if ($bufferedTools !== []) {
                                foreach ($bufferedTools as $bufferedTool) {
                                    yield [
                                        'type' => 'toolInputComplete',
                                        'tool' => $bufferedTool['tool'],
                                        'input' => $bufferedTool['input'],
                                        'providerToolCallId' => $bufferedTool['providerToolCallId'],
                                    ];
                                    $lastConsumedSeq = max($lastConsumedSeq, $bufferedTool['seq']);
                                }
                                $bufferedTools = [];
                                $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                                $this->attempts->advanceConsumedEventSeq(
                                    identity: $this->turnIdentity,
                                    fullInputDigest: $fullInputDigest,
                                    taskId: $taskId,
                                    lastConsumedEventSeq: $lastConsumedSeq,
                                    lastUsageEventSeq: $lastUsageEventSeq,
                                    recordedInputTokens: $totalInputTokens,
                                    recordedOutputTokens: $totalOutputTokens,
                                );
                            }

                            continue;
                        }

                        if ($eventType === 'text_delta' || $eventType === 'textDelta') {
                            if (! is_string($event['text'] ?? null)) {
                                throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                            }
                            yield [
                                'type' => 'textDelta',
                                'text' => $event['text'],
                            ];
                            if ($bufferedTools === []) {
                                $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                                $this->attempts->advanceConsumedEventSeq(
                                    identity: $this->turnIdentity,
                                    fullInputDigest: $fullInputDigest,
                                    taskId: $taskId,
                                    lastConsumedEventSeq: $lastConsumedSeq,
                                    lastUsageEventSeq: $lastUsageEventSeq,
                                    recordedInputTokens: $totalInputTokens,
                                    recordedOutputTokens: $totalOutputTokens,
                                );
                            }

                            continue;
                        }

                        if ($eventType === 'tool_call' || $eventType === 'toolInputComplete') {
                            $toolName = $event['tool'] ?? null;
                            if (! is_string($toolName) || $toolName === '') {
                                throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                            }
                            $rawToolInput = $event['input'] ?? '{}';
                            $encodedInput = is_string($rawToolInput)
                                ? $rawToolInput
                                : json_encode($rawToolInput, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                            $providerCallId = $event['provider_tool_call_id'] ?? $event['providerToolCallId'] ?? null;
                            $normalizedTool = [
                                'seq' => $eventSeq,
                                'tool' => $toolName,
                                'input' => $encodedInput,
                                'providerToolCallId' => is_string($providerCallId) && $providerCallId !== '' ? $providerCallId : null,
                            ];

                            // КРИТИЧНО (Audit A5 #24, LlmPort.php:28): буферизуем `tool_call` до прихода
                            // верифицированного `usage`, чтобы проверка бюджета ВСЕГДА шла до вызова `Office`!
                            if (! $usageReceived) {
                                $bufferedTools[] = $normalizedTool;

                                continue;
                            }

                            if ($profile->exceedsUsageBudget($totalInputTokens, $totalOutputTokens)) {
                                $bufferedTools = [];
                                yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                                return;
                            }

                            yield [
                                'type' => 'toolInputComplete',
                                'tool' => $normalizedTool['tool'],
                                'input' => $normalizedTool['input'],
                                'providerToolCallId' => $normalizedTool['providerToolCallId'],
                            ];
                            $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                            $this->attempts->advanceConsumedEventSeq(
                                identity: $this->turnIdentity,
                                fullInputDigest: $fullInputDigest,
                                taskId: $taskId,
                                lastConsumedEventSeq: $lastConsumedSeq,
                                lastUsageEventSeq: $lastUsageEventSeq,
                                recordedInputTokens: $totalInputTokens,
                                recordedOutputTokens: $totalOutputTokens,
                            );

                            continue;
                        }

                        if ($eventType === 'failed') {
                            if (($event['retryable'] ?? false) === true) {
                                $failedEventRetryable = true;
                            }
                            if ($bufferedTools === []) {
                                $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                            }

                            continue;
                        }

                        if ($eventType === 'status' || $eventType === 'completed') {
                            if ($bufferedTools === [] && $eventType === 'status') {
                                $lastConsumedSeq = max($lastConsumedSeq, $eventSeq);
                                $this->attempts->advanceConsumedEventSeq(
                                    identity: $this->turnIdentity,
                                    fullInputDigest: $fullInputDigest,
                                    taskId: $taskId,
                                    lastConsumedEventSeq: $lastConsumedSeq,
                                    lastUsageEventSeq: $lastUsageEventSeq,
                                    recordedInputTokens: $totalInputTokens,
                                    recordedOutputTokens: $totalOutputTokens,
                                );
                            }

                            continue;
                        }

                        throw OfficeException::temporarilyUnavailable('ai.malformed_events_payload');
                    }

                    $runStatus = is_string($body['status'] ?? null) ? strtolower($body['status']) : 'running';
                    $failureReason = is_string($body['error_code'] ?? null) ? $body['error_code'] : null;
                    $cursor = $nextCursor;
                } while ($cursor !== null);

                // Все страницы текущей выборки исчерпаны (`$cursor === null`).
                if ($runStatus === 'completed') {
                    if (! $usageReceived) {
                        // Fail-closed (Audit A4 #17, A5 #24): завершённый запуск без верифицированного usage
                        // НИКОГДА не выдаёт буферизованные tool calls или `finish`!
                        throw OfficeException::temporarilyUnavailable('ai.missing_verified_usage_event');
                    }

                    if ($profile->exceedsUsageBudget($totalInputTokens, $totalOutputTokens)) {
                        $bufferedTools = [];
                        yield ['type' => 'error', 'code' => ErrorCode::LimitExceeded];

                        return;
                    }

                    if ($bufferedTools !== []) {
                        foreach ($bufferedTools as $bufferedTool) {
                            yield [
                                'type' => 'toolInputComplete',
                                'tool' => $bufferedTool['tool'],
                                'input' => $bufferedTool['input'],
                                'providerToolCallId' => $bufferedTool['providerToolCallId'],
                            ];
                            $lastConsumedSeq = max($lastConsumedSeq, $bufferedTool['seq']);
                        }
                        $bufferedTools = [];
                    }

                    if ($afterSeq > $lastConsumedSeq) {
                        $lastConsumedSeq = $afterSeq;
                    }
                    $this->attempts->advanceConsumedEventSeq(
                        identity: $this->turnIdentity,
                        fullInputDigest: $fullInputDigest,
                        taskId: $taskId,
                        lastConsumedEventSeq: $lastConsumedSeq,
                        lastUsageEventSeq: $lastUsageEventSeq,
                        recordedInputTokens: $totalInputTokens,
                        recordedOutputTokens: $totalOutputTokens,
                    );

                    yield ['type' => 'finish'];

                    return;
                }

                if (in_array($runStatus, ['failed', 'cancelled', 'rejected'], true)) {
                    if (
                        $runStatus === 'failed'
                        && ($failedEventRetryable || in_array($failureReason, ['provider_unavailable', 'timeout', 'temporarily_unavailable'], true))
                    ) {
                        throw OfficeException::temporarilyUnavailable('ai.run_failed_retryable');
                    }

                    $code = match ($failureReason) {
                        'budget_exceeded', 'quota_exceeded', 'rate_limited' => ErrorCode::LimitExceeded,
                        'invalid' => ErrorCode::InvalidInput,
                        default => ErrorCode::PreconditionFailed,
                    };
                    yield ['type' => 'error', 'code' => $code];

                    return;
                }

                if (! $sawAnyEventInPoll && $this->pollIntervalMs > 0) {
                    usleep($this->pollIntervalMs * 1000);
                }
            }

            // Запуск не завершился за выделенное окно поллинга — сохраняем run retryable в `reconcile`!
            throw OfficeException::temporarilyUnavailable('ai.events_poll_timeout');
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

        /**
         * КРИТИЧНО (Audit A5 #14):
         * - При временном сбое Wire (`! $result->ok() || $result->pending()`) бросает
         *   `OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable')`,
         *   сохраняя run retryable и НЕ отзывая run-делегацию!
         * - Возвращает all-denied `HostProfile(commands: [], maxTokens: 0, maxCostMicros: 0)`
         *   ИСКЛЮЧИТЕЛЬНО при подтверждённом владельцем `outcome === 'deny'`.
         */
        public function profile(AiCallContext $context): HostProfile
        {
            $featureKey = $context->profile === 'sheets' ? 'vaulter.ai.sheets' : 'vaulter.ai.documents';
            $decisions = $this->entitlements->checkMany(
                tenantId: $context->tenantId,
                actorRef: $context->effectiveSubject,
                featureKeys: [$featureKey],
                serviceContexts: ['school_lesson'],
                purpose: 'vaulter_ai.entitlement_check',
                throwOnUnavailable: true,
            );
            $entitlement = $decisions[$featureKey];

            if (! $entitlement['allowed']) {
                // Подтверждённый владельцем `outcome === 'deny'`: команды редактирования пусты, бюджет 0.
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
                throwOnUnavailable: true,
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
     * Инварианты v6.0 (Audit A3 #21; Audit A4 #14, #15, #16, #18; Audit A5 #11, #14, #15, #16, #24):
     * 1. `dispatch()` НИКОГДА не вызывает `executeRun()` синхронно: выпускает делегацию через
     *    `FilesRunDelegationCredentialProvider::mintForHttpDispatch()`, выделяет явный `turn_seq`
     *    и ставит `ResumeOfficeRun` в очередь `office-agent` через `OfficeRunQueueDispatcher`!
     * 2. `executeRun()` захватывает durable lease через `claimLease()`, затем загружает `$profile`:
     *    - временный сбой Commerce (`OfficeException::temporarilyUnavailable`) освобождает lease
     *      с `'reconcile'` и пробрасывается БЕЗ терминального `rejected` и БЕЗ отзыва делегации!
     *    - подтверждённый отзыв entitlement (`commands === [] && maxTokens === 0 && maxCostMicros === 0`)
     *      НЕМЕДЛЕННО отзывает делегацию и завершает run как `'rejected'` (0 AI egress, 0 commit resumption!).
     * 3. Требует явный персистированный `turn_seq` (НИКОГДА `count($priorSteps) + 1`!).
     * 4. При потреблении `LlmPort::stream()` проверяет `$profile->exceedsUsageBudget(...)` немедленно
     *    после `usage` ДО диспетчеризации любого `toolInputComplete` в `Office` и отказывает fail-closed,
     *    если `toolInputComplete` пришёл без предварительного верифицированного `usage`!
     * 5. При временной `OfficeException` (или `error` с `ErrorCode::TemporarilyUnavailable`) освобождает
     *    lease в `'reconcile'` и пробрасывает исключение, сохраняя run resumable и делегацию!
     * 6. Проверяет булев возврат `$this->runs->finishRun(...)` — при `false` бросает
     *    `OfficeException::temporarilyUnavailable('vaulter_ai.lease_lost_on_finish')`!
     */
    final readonly class EdufyResumableOfficeExecutor implements ResumableOfficeExecutor
    {
        public const string KEY = 'edufy-controllm';

        private const int DEFAULT_LEASE_SECONDS = 90;

        private const int DEFAULT_LEASE_SAFETY_MARGIN_SECONDS = 10;

        /**
         * @param  Closure(AiCallContext, TurnAttemptIdentity): LlmPort  $portFactory
         * @param  (Closure(): int)|null  $nowEpochProvider
         */
        public function __construct(
            private Runs $runs,
            private HostPolicy $policy,
            private RunStateReducer $stateReducer,
            private Office $office,
            private StepCommitCoordinator $commits,
            private Closure $portFactory,
            private ?VaulterAiTurnAttemptStore $turnAttempts = null,
            private ?RunDelegationRevoker $delegationRevoker = null,
            private ?RunLeaseRenewer $leaseRenewer = null,
            private ?Closure $nowEpochProvider = null,
            private int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
            private int $leaseSafetyMarginSeconds = self::DEFAULT_LEASE_SAFETY_MARGIN_SECONDS,
            private ?FilesRunDelegationCredentialProvider $delegationProvider = null,
            private ?OfficeRunQueueDispatcher $queueDispatcher = null,
        ) {}

        public function key(): string
        {
            return self::KEY;
        }

        /**
         * HTTP-граница запуска `OfficeExecutor::dispatch()` (Audit A5 #11):
         * РЕАЛЬНО выпускает делегацию через `mintForHttpDispatch()`, выделяет явный `turn_seq`
         * и ставит `ResumeOfficeRun` в очередь `office-agent` — НИКОГДА не вызывает `executeRun()` синхронно!
         *
         * @param  array<string, mixed>  $payload
         */
        public function dispatch(AiCallContext $context, array $payload): void
        {
            $profile = $this->policy->profile($context);
            if (self::isRevokedEntitlement($profile)) {
                throw OfficeException::preconditionFailed('vaulter_ai.entitlement_revoked');
            }

            $runId = is_string($payload['run_id'] ?? null) ? $payload['run_id'] : '';
            $sourceEventId = is_string($payload['source_event_id'] ?? null) ? $payload['source_event_id'] : '';
            $liveCredential = is_string($payload['live_school_source_credential'] ?? null)
                ? $payload['live_school_source_credential']
                : (is_string($context->attributes['actor_credential'] ?? null) ? $context->attributes['actor_credential'] : '');
            $ttlSeconds = is_int($payload['ttl_seconds'] ?? null)
                ? $payload['ttl_seconds']
                : FilesRunDelegationCredentialProvider::MAX_TTL_SECONDS;

            if (
                $runId === ''
                || $sourceEventId === ''
                || $liveCredential === ''
                || $this->delegationProvider === null
                || $this->turnAttempts === null
                || $this->queueDispatcher === null
            ) {
                throw OfficeException::preconditionFailed('vaulter_ai.dispatch_dependencies_missing');
            }

            $schoolId = is_string($context->attributes['school_id'] ?? null) && $context->attributes['school_id'] !== ''
                ? $context->attributes['school_id']
                : $context->tenantId;
            $actorId = OfficeRunDispatcher::extractActorUuid($context->effectiveSubject);

            $this->delegationProvider->mintForHttpDispatch(
                tenantId: $context->tenantId,
                runId: $runId,
                schoolId: $schoolId,
                actorId: $actorId,
                liveSchoolSourceCredential: $liveCredential,
                ttlSeconds: $ttlSeconds,
            );

            try {
                $this->turnAttempts->allocateOrGetTurnSeq($context->tenantId, $runId, $sourceEventId);
                $this->queueDispatcher->enqueueResume($context->tenantId, $runId);
            } catch (Throwable $failure) {
                $this->delegationProvider->revokeForRun($context->tenantId, $runId, $schoolId, 'dispatch_failed');

                throw $failure;
            }
        }

        public function executeRun(AiCallContext $context, string $runId): OfficeRun
        {
            $run = $this->runs->find($context, $runId) ?? throw OfficeException::resourceUnavailable();
            if (in_array($run->state, ['completed', 'rejected', 'cancelled'], true)) {
                return $run;
            }
            if (($run->input['executor'] ?? self::KEY) !== self::KEY) {
                throw OfficeException::preconditionFailed();
            }

            $lease = $this->runs->claimLease($context, $runId, $this->leaseSeconds);
            if ($lease === null) {
                return $this->runs->find($context, $runId) ?? $run;
            }

            $leaseDeadlineEpoch = $this->nowEpoch() + $this->leaseSeconds;
            $leaseLost = false;

            try {
                // Загрузка `HostProfile` внутри `try`: при временном сбое Commerce бросается
                // `OfficeException::temporarilyUnavailable('commerce.entitlements_unavailable')`,
                // блок `catch` вызывает `releaseLease(..., 'reconcile')` и сохраняет run + делегацию (Audit A5 #14)!
                $profile = $this->policy->profile($context);
                if (
                    ($run->input['profile'] ?? $profile->name) !== $profile->name
                    || $run->profileRevision !== $profile->revision
                ) {
                    throw OfficeException::preconditionFailed();
                }

                // КРИТИЧНО (Audit A4 #16): подтверждённый отзыв entitlement (`outcome === 'deny'`)
                // проверяется ДО возобновления saved commit-шагов и ДО любого обращения к `LlmPort::stream()`!
                if (self::isRevokedEntitlement($profile)) {
                    $this->revokeRunDelegation($context, $runId, 'entitlement_revoked');
                    $this->runs->recordStep(
                        context: $context,
                        runId: $runId,
                        operation: OfficeOperation::Status,
                        state: 'failed',
                        compactResult: ['reason' => 'entitlement_revoked'],
                        safeError: 'entitlement_revoked',
                    );
                    $revocationFinished = $this->runs->finishRun($context, $runId, $lease, 'rejected');
                    if (! $revocationFinished) {
                        $leaseLost = true;
                        throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_lost_on_revocation');
                    }

                    return $this->runs->find($context, $runId) ?? $run;
                }

                // КРИТИЧНО (Audit A4 #15): явный персистированный `turn_seq` ДО возобновления/стрима
                // (НИКОГДА не вычислять `count($priorSteps) + 1`, которое сдвигается после записи `usage`!).
                $turnSeq = $this->resolveExplicitTurnSeq($context, $run);

                $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);

                // Возобновляем ранее начатые durable commit-шаги до обращения к LLM и учитываем ранее записанный usage.
                $priorSteps = $this->runs->listSteps($context, $runId);
                $inputTokens = 0;
                $outputTokens = 0;
                $verifiedUsageSeen = false;
                foreach ($priorSteps as $step) {
                    if ($step->inputTokens !== null || $step->outputTokens !== null) {
                        $inputTokens += (int) ($step->inputTokens ?? 0);
                        $outputTokens += (int) ($step->outputTokens ?? 0);
                        $verifiedUsageSeen = true;
                    }
                    if ($step->operation === OfficeOperation::Commit && in_array($step->state, ['waiting', 'dispatched'], true)) {
                        $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);
                        $this->commits->resumeStep($context, $runId, $step->stepId);
                    }
                }

                $messages = is_array($run->input['messages'] ?? null) ? $run->input['messages'] : [];
                $tools = is_array($run->input['tools'] ?? null) ? $run->input['tools'] : [];

                $turnIdentity = new TurnAttemptIdentity(
                    tenantId: $context->tenantId,
                    runId: $run->runId,
                    sourceEventId: $run->sourceEventId,
                    turnSeq: $turnSeq,
                );
                $port = ($this->portFactory)($context, $turnIdentity);

                $assistantText = '';
                $budgetExceeded = $verifiedUsageSeen && $profile->exceedsUsageBudget($inputTokens, $outputTokens);
                $finished = false;
                $executionFailed = $budgetExceeded;

                if (! $budgetExceeded) {
                    foreach ($port->stream($messages, $tools, $profile, static fn (): bool => false) as $event) {
                        $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);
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
                            $verifiedUsageSeen = true;
                            $this->runs->recordStep(
                                context: $context,
                                runId: $runId,
                                operation: OfficeOperation::Status,
                                state: 'finished',
                                inputTokens: $in,
                                outputTokens: $out,
                            );

                            // КРИТИЧНО (Audit A5 #24): проверка бюджета НЕМЕДЛЕННО после `usage`
                            // ДО диспетчеризации любого `toolInputComplete` в `Office`!
                            if ($profile->exceedsUsageBudget($inputTokens, $outputTokens)) {
                                $budgetExceeded = true;
                                $executionFailed = true;
                                break;
                            }

                            continue;
                        }

                        if ($type === 'toolInputComplete' || $type === 'tool_call') {
                            // Fail-closed (Audit A5 #24): инструмент НИКОГДА не доходит до `Office`
                            // без предшествующего верифицированного `usage` и прохождения лимита бюджета!
                            if (! $verifiedUsageSeen || $budgetExceeded || $profile->exceedsUsageBudget($inputTokens, $outputTokens)) {
                                $executionFailed = true;
                                break;
                            }

                            $toolFailed = $this->dispatchToolEvent($context, $runId, $event);
                            if ($toolFailed) {
                                $executionFailed = true;
                            }

                            continue;
                        }

                        if ($type === 'error') {
                            $errorCode = $event['code'] ?? null;
                            if ($errorCode === ErrorCode::TemporarilyUnavailable) {
                                // Временная ошибка AI: освобождаем lease в `reconcile` без терминального reject (Audit A5 #14)!
                                throw OfficeException::temporarilyUnavailable('vaulter_ai.llm_temporarily_unavailable');
                            }
                            $executionFailed = true;
                            break;
                        }

                        if ($type === 'finish') {
                            $finished = true;
                            break;
                        }
                    }
                }

                if ($assistantText !== '') {
                    $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);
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

                $leaseDeadlineEpoch = $this->ensureLeaseAlive($context, $runId, $lease, $leaseDeadlineEpoch);

                // КРИТИЧНО (Audit A4 #18): обязательная проверка булевого результата `finishRun()`!
                // При `false` (lease истёк) бросаем retryable `OfficeException::temporarilyUnavailable`,
                // чтобы воркер очереди не потерял завершение запуска молча.
                $persisted = $this->runs->finishRun($context, $runId, $lease, $nextState);
                if (! $persisted) {
                    $leaseLost = true;
                    throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_lost_on_finish');
                }

                if (in_array($nextState, ['completed', 'rejected', 'cancelled'], true)) {
                    $this->revokeRunDelegation($context, $runId, 'run_terminal_'.$nextState);
                }

                return $this->runs->find($context, $runId) ?? $run;
            } catch (Throwable $failure) {
                if (! $leaseLost) {
                    $this->runs->releaseLease($context, $runId, $lease, 'reconcile');
                }

                throw $failure;
            }
        }

        public static function isRevokedEntitlement(HostProfile $profile): bool
        {
            return $profile->commands === []
                && $profile->maxTokens === 0
                && $profile->maxCostMicros === 0;
        }

        private function resolveExplicitTurnSeq(AiCallContext $context, OfficeRun $run): int
        {
            if (is_array($run->input) && array_key_exists('turn_seq', $run->input)) {
                $raw = $run->input['turn_seq'];
                if (! is_int($raw) || $raw < 1) {
                    throw OfficeException::preconditionFailed('vaulter_ai.invalid_turn_seq');
                }

                return $raw;
            }

            if ($this->turnAttempts !== null) {
                $allocated = $this->turnAttempts->allocateOrGetTurnSeq(
                    tenantId: $context->tenantId,
                    runId: $run->runId,
                    sourceEventId: $run->sourceEventId,
                );
                if ($allocated < 1) {
                    throw OfficeException::preconditionFailed('vaulter_ai.invalid_turn_seq');
                }

                return $allocated;
            }

            throw OfficeException::preconditionFailed('vaulter_ai.missing_turn_seq');
        }

        private function ensureLeaseAlive(AiCallContext $context, string $runId, string $leaseToken, int $leaseDeadlineEpoch): int
        {
            $now = $this->nowEpoch();
            if ($now < $leaseDeadlineEpoch - $this->leaseSafetyMarginSeconds) {
                return $leaseDeadlineEpoch;
            }

            if ($this->leaseRenewer !== null && $now < $leaseDeadlineEpoch) {
                if ($this->leaseRenewer->renew($context, $runId, $leaseToken, $this->leaseSeconds)) {
                    return $now + $this->leaseSeconds;
                }
                throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_expired');
            }

            if ($now >= $leaseDeadlineEpoch) {
                throw OfficeException::temporarilyUnavailable('vaulter_ai.lease_expired');
            }

            return $leaseDeadlineEpoch;
        }

        private function nowEpoch(): int
        {
            return $this->nowEpochProvider !== null ? ($this->nowEpochProvider)() : time();
        }

        private function revokeRunDelegation(AiCallContext $context, string $runId, string $reason): void
        {
            if ($this->delegationRevoker === null) {
                return;
            }

            $schoolId = is_string($context->attributes['school_id'] ?? null) && $context->attributes['school_id'] !== ''
                ? $context->attributes['school_id']
                : $context->tenantId;
            $this->delegationRevoker->revokeForRun($context->tenantId, $runId, $schoolId, $reason);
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

            try {
                $decisions = $this->entitlements->checkMany(
                    tenantId: $tenantId,
                    actorRef: $actorRef,
                    featureKeys: array_values($featureKeys),
                    serviceContexts: ['school_lesson'],
                    purpose: 'vaulter.route_entitlement_check',
                    throwOnUnavailable: true,
                );
            } catch (OfficeException) {
                return new Response('Entitlement service temporarily unavailable.', Response::HTTP_SERVICE_UNAVAILABLE);
            }

            foreach ($featureKeys as $key) {
                if (($decisions[$key]['allowed'] ?? false) === true) {
                    return $next($request);
                }
            }

            return new Response('Tenant is not entitled to requested Vaulter feature.', Response::HTTP_FORBIDDEN);
        }
    }
}
