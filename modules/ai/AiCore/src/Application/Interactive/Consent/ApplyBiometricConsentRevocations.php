<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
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
 */
final readonly class ApplyBiometricConsentRevocations
{
    /** @deprecated Legacy worker identifiers. Current workers coordinate through ConsentRevocationLease. */
    public const int LOCK_CLASS_ID = 0x4149_434F;

    /** @deprecated */
    public const int LOCK_OBJ_ID = 0x4E53_454E;

    private const int MAX_BATCH = 20;

    private const int MAX_REASON_LENGTH = 500;

    private const int MAX_OPERATOR_LENGTH = 120;

    public function __construct(
        private InteractiveConsentGate $gate,
        private TenantContext $tenant,
        private AuditPort $audit,
        private ConsentRevocationLease $lease = new ConsentRevocationLease(),
    ) {}

    /** @return array{applied: int, unresolved: int} */
    public function execute(string $ownerLabel = 'apply'): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Consent owner reads run after delivery commit, outside SQL locks.');
        }

        return $this->withLease($ownerLabel, function (string $token): array {
            $applied = 0;
            $rows = $this->intents()
                ->where('state', 'pending')
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit(self::MAX_BATCH)
                ->get();

            foreach ($rows as $row) {
                $this->renewOrFail($token);
                if (! $this->transition($row->id, 'pending', 'submitting', $token)) {
                    throw new RuntimeException("Carrier intent {$row->id} could not be claimed under the current lease.");
                }

                try {
                    $this->tenant->runFor(TenantKey::platform(), fn () => $this->gate->enforceActive($row->idempotency_key));
                    $this->renewOrFail($token);
                    $confirmed = $this->transition($row->id, 'submitting', 'confirmed', $token);
                } catch (Throwable $error) {
                    $this->markUncertain($row->id, 'submitting', $token, $error);
                    Log::warning('ai.biometric_consent.unresolved', ['event_id' => $row->event_id, 'exception' => $error::class]);

                    continue;
                }

                if (! $confirmed) {
                    throw new RuntimeException("Carrier intent {$row->id} could not be confirmed under the current lease.");
                }
                $applied++;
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
    public function reconcile(
        array $intentIds,
        string $reason,
        ?string $operatorId = null,
        string $ownerLabel = 'reconcile',
    ): array {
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

        // Pre-validate the whole explicit batch before acquiring the lease or mutating any row.
        $this->loadValidatableBatch($normalizedIds);

        return $this->withLease($ownerLabel, function (string $token) use ($normalizedIds, $trimmedReason, $normalizedOperator): array {
            $rows = $this->loadValidatableBatch($normalizedIds);
            $reconciled = 0;
            $failed = 0;

            foreach ($rows as $row) {
                $this->renewOrFail($token);

                $current = $this->intents()->where('id', $row->id)->first();
                if ($current === null || ! in_array($current->state, ['submitting', 'uncertain'], true)) {
                    throw new LogicException("Carrier intent {$row->id} left reconcilable state before enforcement.");
                }

                try {
                    $this->tenant->runFor(TenantKey::platform(), fn () => $this->gate->enforceActive($current->idempotency_key));
                    $this->renewOrFail($token);

                    $confirmed = DB::transaction(function () use ($token, $current, $trimmedReason, $normalizedOperator): bool {
                        if (! $this->transition($current->id, $current->state, 'confirmed', $token)) {
                            return false;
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

                        return true;
                    });
                } catch (Throwable $error) {
                    $this->markUncertain($current->id, $current->state, $token, $error);
                    Log::warning('ai.biometric_consent.reconcile_failed', [
                        'intent_id' => $current->id,
                        'event_id' => $current->event_id,
                        'exception' => $error::class,
                    ]);
                    $failed++;

                    continue;
                }

                if (! $confirmed) {
                    throw new RuntimeException("Carrier intent {$current->id} could not be reconciled under the current lease.");
                }
                $reconciled++;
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
     * @template T
     *
     * @param  callable(string): T  $operation
     * @return T
     */
    private function withLease(string $ownerLabel, callable $operation): mixed
    {
        $token = $this->lease->acquire(ownerLabel: $ownerLabel);

        try {
            return $operation($token);
        } finally {
            try {
                $this->lease->release($token);
            } catch (Throwable) {
                // A failed release expires by TTL. Preserve the operation's outcome.
            }
        }
    }

    private function renewOrFail(string $token): void
    {
        if (! $this->lease->renew($token)) {
            throw new RuntimeException('Biometric consent worker lease expired or was taken over.');
        }
    }

    private function transition(string $id, string $from, string $to, string $token): bool
    {
        $intent = $this->intents()->where('id', $id)->where('state', $from);

        return $this->lease->applyFence($intent, $token)->update(['state' => $to]) === 1;
    }

    private function markUncertain(string $id, string $from, string $token, Throwable $error): void
    {
        if (! $this->lease->isHeldBy($token)) {
            throw new RuntimeException('Biometric consent worker lease expired or was taken over.', 0, $error);
        }

        if (! $this->transition($id, $from, 'uncertain', $token)) {
            throw new RuntimeException("Carrier intent {$id} could not be marked uncertain under the current lease.", 0, $error);
        }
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
