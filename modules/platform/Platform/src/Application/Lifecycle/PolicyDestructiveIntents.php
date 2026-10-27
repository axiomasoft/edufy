<?php

declare(strict_types=1);

namespace Platform\Application\Lifecycle;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\RetentionPolicyIntent;
use Platform\Domain\Settings\SettingsScopeRegistry;
use Platform\Infrastructure\Settings\SettingsCatalog;

/**
 * @internal Platform-owned policy custody only; no provider call or deletion permission.
 * One operation binds one immutable batch digest, one school and one policy, including its floor.
 * An in-flight record means execution may have happened. Time and connection loss cannot release it.
 */
final readonly class PolicyDestructiveIntents
{
    private const MAX_OUTSTANDING_PER_SCHOOL = 16;

    public function __construct(
        private TenantContext $tenant,
        private SettingsPort $settings,
        private SettingsCatalog $catalog,
        private SettingsScopeRegistry $scopes,
    ) {}

    /** @return array<string, mixed> A durable record, including terminal status on a retry; never authorization. */
    public function acquire(string $operationId, string $policyKey, string $batchHash): array
    {
        return $this->acquireIntent($operationId, $policyKey, $batchHash, null);
    }

    /** @return array<string, mixed> Caller identity comes only from the authenticated owner handler. */
    public function acquireForCaller(string $callerService, string $operationId, string $policyKey, string $batchHash): array
    {
        $this->caller($callerService);

        return $this->acquireIntent($operationId, $policyKey, $batchHash, $callerService);
    }

    /** @return array<string, mixed> Current owner state; a missing or mismatched identity discloses no record. */
    public function readForCaller(string $callerService, string $operationId, string $policyKey, string $batchHash): array
    {
        $this->caller($callerService);
        $this->identity($operationId, $batchHash);
        $existing = $this->records($this->school())->where('operation_id', $operationId)->first();
        if ($existing === null || $existing->caller_service !== $callerService
            || $existing->policy_key !== $policyKey || $existing->batch_hash !== $batchHash) {
            throw new InvalidArgumentException('Retention operation identity does not match.');
        }

        return $this->record($existing);
    }

    private function caller(string $callerService): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $callerService) !== 1 || $callerService === 'platform') {
            throw new InvalidArgumentException('Retention intent requires an authenticated foreign caller.');
        }
    }

    /** @return array<string, mixed> */
    private function acquireIntent(string $operationId, string $policyKey, string $batchHash, ?string $callerService): array
    {
        $school = $this->school();
        $this->identity($operationId, $batchHash);
        if (preg_match('/^[a-z][a-z0-9_]*\.(?:[a-z][a-z0-9_]*_)?retention_days$/D', $policyKey) !== 1 || strlen($policyKey) > 120) {
            throw new LogicException('An explicit retention-days policy is required.');
        }

        return $this->transaction(function () use ($operationId, $policyKey, $batchHash, $school, $callerService): array {
            $existing = $this->records($school)->where('operation_id', $operationId)->first();
            if ($existing !== null) {
                if ($existing->policy_key !== $policyKey || $existing->batch_hash !== $batchHash || $existing->caller_service !== $callerService) {
                    throw new InvalidArgumentException('Retention operation identity was reused for different input.');
                }

                return $this->record($existing);
            }
            if ($this->records($school)->where('status', 'in_flight')->count() >= self::MAX_OUTSTANDING_PER_SCHOOL) {
                throw new LogicException('School retention intent capacity is exhausted.');
            }
            $explanation = $this->settings->explain(key: $policyKey, authoritative: true);
            $days = $explanation['value'];
            $ids = $explanation['scope_ids'];
            if (! is_int($days) || $days <= 0 || ! is_array($ids) || ($ids['school'] ?? null) !== $school
                || array_diff(array_keys($ids), ['school', 'region', 'country']) !== []) {
                throw new LogicException('Retention intent requires a finite school policy and supported ancestry.');
            }
            // External parent callbacks have no durable writer barrier in this owner.
            $this->scopes->assertStoredAncestry(scopeIds: $ids);
            $guards = ['level:platform'];
            foreach ($ids as $level => $id) {
                if (! is_string($id) || ! Str::isUuid($id) || strtolower($id) !== $id) {
                    throw new LogicException('Retention intent ancestry requires canonical UUIDs.');
                }
                $guards[] = "ancestry:{$level}:{$id}";
                $guards[] = 'level:'.$level;
            }
            $definitions = $this->catalog->definitionsFor(keys: [$policyKey]);
            foreach ($definitions as $key => $definition) {
                if (array_diff($definition->scope_levels, ['school', 'region', 'country']) !== []) {
                    throw new LogicException('Retention intent does not support this policy scope.');
                }
                $guards[] = 'definition:'.$key;
                $guards[] = "value:{$key}:platform:platform";
                foreach ($definition->scope_levels as $level) {
                    // Include inactive levels and absent overrides: activation can change effective policy too.
                    $guards[] = 'level:'.$level;
                    if (isset($ids[$level])) {
                        $guards[] = "value:{$key}:{$level}:{$ids[$level]}";
                    }
                }
            }
            $guards = array_values(array_unique($guards));
            sort($guards, SORT_STRING);
            if (count($guards) > 32) {
                throw new LogicException('Retention intent scope exceeds its guard bound.');
            }
            $this->records($school)->insert([
                'operation_id' => $operationId, 'school_id' => $school, 'policy_key' => $policyKey, 'caller_service' => $callerService,
                'batch_hash' => $batchHash, 'retention_days' => $days,
                'scope_ids' => json_encode($ids, JSON_THROW_ON_ERROR), 'guards' => json_encode($guards, JSON_THROW_ON_ERROR),
                'status' => 'in_flight', 'created_at' => now(),
            ]);

            return $this->record($this->records($school)->where('operation_id', $operationId)->firstOrFail());
        });
    }

    /**
     * Only the owner may attest known completion or confirmed non-execution, bound to a durable receipt.
     * A timeout, exception, cancellation request or elapsed age is not such evidence. No auto-completion exists.
     *
     * @return array<string, mixed>
     */
    public function complete(string $operationId, string $batchHash, string $outcome, string $receiptHash): array
    {
        $school = $this->school();
        $this->identity($operationId, $batchHash);
        if (! in_array($outcome, ['completed', 'not_executed'], true) || preg_match('/^[0-9a-f]{64}$/D', $receiptHash) !== 1) {
            throw new LogicException('Completion requires an explicit known outcome and receipt hash.');
        }

        return $this->transaction(function () use ($school, $operationId, $batchHash, $outcome, $receiptHash): array {
            $query = $this->records($school)->where('operation_id', $operationId);
            $existing = (clone $query)->first();
            if ($existing === null || $existing->batch_hash !== $batchHash) {
                throw new LogicException('Retention operation does not match this school and batch.');
            }
            if ($existing->status !== 'in_flight') {
                if ($existing->status !== $outcome || $existing->completion_receipt_hash !== $receiptHash) {
                    throw new LogicException('Retention terminal outcome cannot be changed.');
                }

                return $this->record($existing);
            }
            $query->update(['status' => $outcome, 'completed_at' => now(), 'completion_receipt_hash' => $receiptHash]);

            return $this->record($query->firstOrFail());
        });
    }

    private function school(): string
    {
        $key = $this->tenant->key();
        if ($key->type !== 'school' || ! is_string($key->id) || ! Str::isUuid($key->id) || strtolower($key->id) !== $key->id) {
            throw new LogicException('Retention intent requires an explicit school tenant.');
        }

        return $key->id;
    }

    private function identity(string $operationId, string $batchHash): void
    {
        if (! Str::isUuid($operationId) || strtolower($operationId) !== $operationId || preg_match('/^[0-9a-f]{64}$/D', $batchHash) !== 1) {
            throw new LogicException('Retention intent requires a stable UUID and SHA-256 batch digest.');
        }
    }

    /** @return Builder<RetentionPolicyIntent> */
    private function records(string $school): Builder
    {
        return RetentionPolicyIntent::query()->where('retention_policy_intents.school_id', $school);
    }

    private function transaction(callable $operation): mixed
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Retention intent must commit independently of caller transactions.');
        }

        return DB::transaction(function () use ($operation): mixed {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            DB::statement("SET LOCAL lock_timeout = '1s'");
            DB::statement("SET LOCAL statement_timeout = '3s'");
            $lock = DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS acquired', ['settings-catalog']);
            if ($lock->acquired !== true) {
                throw new LogicException('Retention policy writer is busy.');
            }

            return $operation();
        });
    }

    /** @return array<string, mixed> */
    private function record(RetentionPolicyIntent $row): array
    {
        return $row->toArray();
    }
}
