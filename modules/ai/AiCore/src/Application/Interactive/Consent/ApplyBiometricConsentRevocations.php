<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Bounded execution and explicit operator reconciliation of biometric consent revocations.
 *
 * Uses one pinned PostgreSQL session advisory lock across owner IO and guarded carrier updates so
 * scheduled workers and operators cannot race on the same student's active interactive sessions.
 */
final readonly class ApplyBiometricConsentRevocations
{
    public const int LOCK_CLASS_ID = 0x4149_434F;

    public const int LOCK_OBJ_ID = 0x4E53_454E;

    private const int MAX_BATCH = 20;

    private const int MAX_REASON_LENGTH = 500;

    private const int MAX_OPERATOR_LENGTH = 120;

    public function __construct(
        private InteractiveConsentGate $gate,
        private TenantContext $tenant,
        private AuditPort $audit,
    ) {}

    /** @return array{applied: int, unresolved: int} */
    public function execute(): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Consent owner reads run after delivery commit, outside SQL locks.');
        }

        return $this->withAdvisoryLock(function (Connection $connection, int $pinnedPid): array {
            $applied = 0;
            $rows = $this->intents()
                ->where('state', 'pending')
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit(self::MAX_BATCH)
                ->get();

            foreach ($rows as $row) {
                $this->assertPinnedSession($connection, $pinnedPid);

                $claim = $this->applyLockGuard(
                    $this->intents()
                        ->where('id', $row->id)
                        ->where('state', 'pending'),
                    $pinnedPid,
                )->update(['state' => 'submitting']);
                if ($claim !== 1) {
                    $this->assertPinnedSession(
                        $connection,
                        $pinnedPid,
                        'Biometric consent advisory lock session was lost before claiming row.',
                    );

                    continue;
                }

                try {
                    $this->tenant->runFor(TenantKey::platform(), fn () => $this->gate->enforceActive($row->idempotency_key));
                    $this->assertPinnedSession($connection, $pinnedPid);

                    $confirmed = $this->applyLockGuard(
                        $this->intents()
                            ->where('id', $row->id)
                            ->where('state', 'submitting'),
                        $pinnedPid,
                    )->update(['state' => 'confirmed']);
                    if ($confirmed !== 1) {
                        $this->assertPinnedSession(
                            $connection,
                            $pinnedPid,
                            'Biometric consent advisory lock session was lost before confirming row.',
                        );

                        throw new LogicException("Carrier intent {$row->id} state changed before confirmation.");
                    }

                    $applied++;
                } catch (Throwable $error) {
                    if (! $this->isPinnedSessionAlive($connection, $pinnedPid)) {
                        throw $error instanceof RuntimeException
                            ? $error
                            : new RuntimeException('Biometric consent advisory lock session was lost before guarded update.', 0, $error);
                    }

                    // As in IntentWorker: one automatic attempt; a crash/submission failure is durable operator work.
                    $uncertain = $this->applyLockGuard(
                        $this->intents()
                            ->where('id', $row->id)
                            ->where('state', 'submitting'),
                        $pinnedPid,
                    )->update(['state' => 'uncertain']);
                    if ($uncertain !== 1) {
                        $this->assertPinnedSession(
                            $connection,
                            $pinnedPid,
                            'Biometric consent advisory lock session was lost before marking row uncertain.',
                        );

                        throw new LogicException("Carrier intent {$row->id} state changed before marking uncertain.");
                    }
                    Log::warning('ai.biometric_consent.unresolved', ['event_id' => $row->event_id, 'exception' => $error::class]);
                }
            }

            return ['applied' => $applied, 'unresolved' => $this->unresolvedCount()];
        });
    }

    /**
     * Explicitly reconcile bounded submitting/uncertain biometric revocation intents with durable audit.
     *
     * @param  array<int, string>  $intentIds
     * @return array{reconciled: int, failed: int, unresolved: int, failed_rows: int}
     */
    public function reconcile(array $intentIds, string $reason, ?string $operatorId = null): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Consent owner reads run after delivery commit, outside SQL locks.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Reconciliation reason must be 1 to 500 non-whitespace characters.');
        }

        $normalizedOperator = $operatorId === null ? null : trim($operatorId);
        if ($normalizedOperator === '') {
            $normalizedOperator = null;
        } elseif ($normalizedOperator !== null && mb_strlen($normalizedOperator) > self::MAX_OPERATOR_LENGTH) {
            throw new InvalidArgumentException('Operator identifier must not exceed 120 characters.');
        }

        if ($intentIds === [] || count($intentIds) > self::MAX_BATCH) {
            throw new InvalidArgumentException('Reconciliation requires between 1 and 20 carrier intent IDs.');
        }

        $normalizedIds = [];
        foreach ($intentIds as $intentId) {
            if (! is_string($intentId) || ! Str::isUuid($intentId)) {
                throw new InvalidArgumentException('Every carrier intent ID must be a valid UUID.');
            }
            $normalizedIds[] = strtolower($intentId);
        }
        $normalizedIds = array_values(array_unique($normalizedIds));

        // Pre-validate the whole explicit batch before taking any lock or mutating any row.
        $this->loadValidatableBatch($normalizedIds);

        return $this->withAdvisoryLock(function (Connection $connection, int $pinnedPid) use ($normalizedIds, $trimmedReason, $normalizedOperator): array {
            $rows = $this->loadValidatableBatch($normalizedIds);
            $reconciled = 0;
            $failed = 0;

            foreach ($rows as $row) {
                $this->assertPinnedSession($connection, $pinnedPid);

                $current = $this->intents()->where('id', $row->id)->first();
                if ($current === null || ! in_array($current->state, ['submitting', 'uncertain'], true)) {
                    throw new LogicException("Carrier intent {$row->id} left reconcilable state before enforcement.");
                }

                try {
                    $this->tenant->runFor(TenantKey::platform(), fn () => $this->gate->enforceActive($current->idempotency_key));
                    $this->assertPinnedSession($connection, $pinnedPid);

                    DB::transaction(function () use ($connection, $pinnedPid, $current, $trimmedReason, $normalizedOperator): void {
                        $this->assertPinnedSession($connection, $pinnedPid);

                        $affected = $this->applyLockGuard(
                            $this->intents()
                                ->where('id', $current->id)
                                ->where('state', $current->state),
                            $pinnedPid,
                        )->update(['state' => 'confirmed']);
                        if ($affected !== 1) {
                            $this->assertPinnedSession(
                                $connection,
                                $pinnedPid,
                                'Biometric consent advisory lock session was lost before reconciliation commit.',
                            );

                            throw new LogicException("Carrier intent {$current->id} state changed before reconciliation commit.");
                        }

                        $this->tenant->runFor(TenantKey::platform(), function () use ($current, $trimmedReason, $normalizedOperator): void {
                            $this->audit->write(new AuditRecord(
                                action: 'ai.biometric_consent.reconciled',
                                actorId: $normalizedOperator !== null && Str::isUuid($normalizedOperator) ? $normalizedOperator : null,
                                actorRole: 'operator',
                                panel: 'console',
                                schoolId: null,
                                objectType: 'carrier_intent',
                                objectId: $current->id,
                                scopeType: 'platform',
                                scopeId: null,
                                payload: [
                                    'intent_id' => $current->id,
                                    'event_id' => $current->event_id,
                                    'student_id' => $current->idempotency_key,
                                    'previous_state' => $current->state,
                                    'reason' => $trimmedReason,
                                    'operator_id' => $normalizedOperator,
                                ],
                            ));
                        });
                    });

                    $reconciled++;
                } catch (Throwable $error) {
                    if (! $this->isPinnedSessionAlive($connection, $pinnedPid)) {
                        throw $error instanceof RuntimeException
                            ? $error
                            : new RuntimeException('Biometric consent advisory lock session was lost before guarded update.', 0, $error);
                    }

                    $uncertain = $this->applyLockGuard(
                        $this->intents()
                            ->where('id', $current->id)
                            ->whereIn('state', ['submitting', 'uncertain']),
                        $pinnedPid,
                    )->update(['state' => 'uncertain']);
                    if ($uncertain !== 1) {
                        $this->assertPinnedSession(
                            $connection,
                            $pinnedPid,
                            'Biometric consent advisory lock session was lost before marking row uncertain.',
                        );

                        throw new LogicException("Carrier intent {$current->id} state changed before marking uncertain.");
                    }
                    Log::warning('ai.biometric_consent.reconcile_failed', [
                        'intent_id' => $current->id,
                        'event_id' => $current->event_id,
                        'exception' => $error::class,
                    ]);
                    $failed++;
                }
            }

            return [
                'reconciled' => $reconciled,
                'failed' => $failed,
                'unresolved' => $this->unresolvedCount(),
                'failed_rows' => $this->failedCount(),
            ];
        });
    }

    /**
     * @param  list<string>  $normalizedIds
     * @return list<object>
     */
    private function loadValidatableBatch(array $normalizedIds): array
    {
        $rows = $this->intents()
            ->whereIn('id', $normalizedIds)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();

        if (count($rows) !== count($normalizedIds)) {
            throw new InvalidArgumentException('One or more requested biometric consent intent IDs do not exist for this consumer.');
        }

        foreach ($rows as $row) {
            if (! in_array($row->state, ['submitting', 'uncertain'], true)) {
                throw new InvalidArgumentException("Carrier intent {$row->id} is in state '{$row->state}'; only submitting or uncertain rows may be reconciled.");
            }
        }

        return $rows;
    }

    /**
     * Acquire the shared PostgreSQL session advisory lock on the pinned writer connection and release it in finally.
     *
     * @template T
     *
     * @param  callable(Connection, int): T  $operation
     * @return T
     */
    private function withAdvisoryLock(callable $operation): mixed
    {
        $connection = DB::connection();
        $row = $connection->selectOne(
            'SELECT pg_try_advisory_lock(?, ?) AS acquired, pg_backend_pid() AS pid',
            [self::LOCK_CLASS_ID, self::LOCK_OBJ_ID],
            false,
        );

        if (! is_object($row) || ! $this->asBool($row->acquired ?? false) || ! is_numeric($row->pid ?? null)) {
            throw new RuntimeException('Biometric consent worker lock is already held by another session.');
        }

        $pid = (int) $row->pid;

        try {
            return $operation($connection, $pid);
        } finally {
            if ($this->isPinnedSessionAlive($connection, $pid)) {
                try {
                    $connection->selectOne(
                        'SELECT pg_advisory_unlock(?, ?)',
                        [self::LOCK_CLASS_ID, self::LOCK_OBJ_ID],
                        false,
                    );
                } catch (Throwable) {
                    // Disconnected sessions drop session advisory locks automatically.
                }
            }
        }
    }

    private function assertPinnedSession(
        Connection $connection,
        int $pinnedPid,
        string $message = 'Biometric consent advisory lock session was lost or reconnected.',
    ): void {
        if (! $this->isPinnedSessionAlive($connection, $pinnedPid)) {
            throw new RuntimeException($message);
        }
    }

    private function applyLockGuard(Builder $query, int $pinnedPid): Builder
    {
        return $query
            ->where(DB::raw('pg_backend_pid()'), $pinnedPid)
            ->whereExists(function (Builder $sub): void {
                $sub->select(DB::raw('1'))
                    ->from('pg_locks')
                    ->where('locktype', 'advisory')
                    ->where('objsubid', 2)
                    ->where('granted', true)
                    ->whereColumn('pid', DB::raw('pg_backend_pid()'))
                    ->where('classid', DB::raw(self::LOCK_CLASS_ID.'::int4'))
                    ->where('objid', DB::raw(self::LOCK_OBJ_ID.'::int4'));
            });
    }

    private function isPinnedSessionAlive(Connection $connection, int $pinnedPid): bool
    {
        try {
            $row = $connection->selectOne(
                "SELECT pg_backend_pid() AS pid, EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND objsubid = 2 AND granted AND pid = pg_backend_pid() AND classid = ?::int4 AND objid = ?::int4) AS held",
                [self::LOCK_CLASS_ID, self::LOCK_OBJ_ID],
                false,
            );

            return is_object($row)
                && is_numeric($row->pid ?? null)
                && (int) $row->pid === $pinnedPid
                && $this->asBool($row->held ?? false);
        } catch (Throwable) {
            return false;
        }
    }

    private function asBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function intents(): Builder
    {
        return DB::table('carrier_intents')
            ->where('kind', RecordBiometricConsentRevocation::KIND)
            ->where('consumer_key', RecordBiometricConsentRevocation::CONSUMER);
    }

    private function unresolvedCount(): int
    {
        return $this->intents()
            ->whereIn('state', ['submitting', 'uncertain', 'failed'])
            ->count();
    }

    private function failedCount(): int
    {
        return $this->intents()
            ->where('state', 'failed')
            ->count();
    }
}
