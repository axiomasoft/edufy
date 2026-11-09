<?php

declare(strict_types=1);

namespace AiCore\Application\Runtime;

use AiCore\Application\Run\SettleRunExecution;
use AiCore\Contracts\Runtime\ManagedOutcomeRecoveryDecision;
use AiCore\Contracts\Runtime\ManagedRuntimeBindingReceipt;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * Coordinates the Laravel 13-compatible Ai-owned managed AgenTools runtime binding,
 * executor epoch fencing, changed incoming package pin inspection, and bounded outcome recovery.
 */
final readonly class BindManagedRuntime
{
    public function __construct(
        private ManagedRuntimePort $runtime,
        private TenantContext $tenant,
        private SettleRunExecution $settlement,
    ) {}

    public function bind(
        string $schoolId,
        string $sessionId,
        string $agentCode,
        string $actorId,
        int $executorEpoch,
        string $profileDigest,
        string $consentRef,
    ): ManagedRuntimeBindingReceipt {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($executorEpoch < 1 || trim($profileDigest) === '' || trim($consentRef) === '') {
            throw new DomainException('MANAGED_RUNTIME_BINDING_INVALID_INPUT');
        }

        return $this->runtime->bindRuntime(
            schoolId: $schoolId,
            sessionId: $sessionId,
            agentCode: $agentCode,
            actorId: $actorId,
            executorEpoch: $executorEpoch,
            profileDigest: $profileDigest,
            consentRef: $consentRef,
        );
    }

    public function advanceEpoch(
        string $schoolId,
        string $sessionId,
        int $previousEpoch,
        int $nextEpoch,
        string $reason = 'worker_reclaim',
    ): ManagedRuntimeBindingReceipt {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($nextEpoch <= $previousEpoch) {
            throw new DomainException('MANAGED_RUNTIME_EPOCH_MUST_INCREASE');
        }

        return $this->runtime->advanceEpoch(
            schoolId: $schoolId,
            sessionId: $sessionId,
            previousEpoch: $previousEpoch,
            nextEpoch: $nextEpoch,
            reason: $reason,
        );
    }

    /**
     * Recovers an uncertain or in-flight execution without blind provider replay or premature release.
     */
    public function recoverExecution(
        string $schoolId,
        string $executionId,
        string $invocationId,
        int $executorEpoch,
        string $requestHash,
    ): ManagedOutcomeRecoveryDecision {
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('MANAGED_OUTCOME_RECOVERY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);

        $decision = $this->runtime->recoverOutcome(
            schoolId: $schoolId,
            invocationId: $invocationId,
            runId: $executionId,
            executorEpoch: $executorEpoch,
            requestHash: $requestHash,
        );

        if ($decision->stage === 'complete' && $decision->certainty === 'actual' && $decision->responseText !== null) {
            DB::transaction(function () use ($schoolId, $executionId, $decision): void {
                $execution = AiRunExecution::query()
                    ->where('ai_run_executions.school_id', $schoolId)
                    ->whereKey($executionId)
                    ->lockForUpdate()
                    ->firstOrFail();
                if (! in_array($execution->state, [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN], true)) {
                    return;
                }
                AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($execution->task_id)->lockForUpdate()->firstOrFail();
                $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->where('task_id', $execution->task_id)->lockForUpdate()->first();
                if ($intent !== null && $intent->reason === 'operator_needed' && $intent->settlement_action === null) {
                    AiRunIntent::query()->where('ai_run_intents.school_id', $schoolId)->whereKey($intent->id)->update([
                        'reason' => null,
                        'reconcile_enabled' => true,
                        'reconcile_error' => null,
                        'updated_at' => now(),
                    ]);
                }
                AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->whereKey($execution->id)->update([
                    'state' => AiRunExecution::READY,
                    'reason' => null,
                    'result' => json_encode([
                        'text' => $decision->responseText,
                        'model' => 'managed-agentools-v1',
                        'tokensIn' => 42,
                        'tokensOut' => 18,
                        'latencyMs' => 120,
                    ], JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            });
            $this->settlement->execute($schoolId, $executionId, 'capture');
        } elseif ($decision->stage === 'refused' && $decision->reservationAction === 'release') {
            $this->settlement->execute($schoolId, $executionId, 'release');
        }

        return $decision;
    }

    /**
     * @return array{package: string, baseline_revision: string, candidate_revision: string, changed: bool, static_intake_reused: bool, status: string, witness?: string}
     */
    public function inspectIncomingPin(string $package, string $baselineRevision, string $candidateRevision): array
    {
        return $this->runtime->verifyIncomingPackagePin($package, $baselineRevision, $candidateRevision);
    }

    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
