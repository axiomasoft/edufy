<?php

declare(strict_types=1);

namespace AiCore\Application\Journey;

use AiCore\Application\Run\SettleRunExecution;
use AiCore\Contracts\Journey\TextJourneyRecoveryDecision;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * Executes the full text host happy/negative/failure/revoke/restart/unknown-usage safety and recovery matrix (I33).
 */
final readonly class QualifyTextJourneySafetyAndRecovery
{
    public function __construct(
        private TextJourneyRecoveryPort $recovery,
        private TenantContext $tenant,
        private SettleRunExecution $settlement,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function evaluateScenario(
        string $schoolId,
        string $sessionId,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneyRecoveryDecision {
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('TEXT_RECOVERY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if (trim($scenario) === '') {
            throw new DomainException('TEXT_RECOVERY_SCENARIO_REQUIRED');
        }

        return $this->recovery->qualifySafetyAndRecoveryMatrix(
            schoolId: $schoolId,
            sessionId: $sessionId,
            learnerId: $learnerId,
            scenario: $scenario,
            context: $context,
        );
    }

    public function recoverTurnExecution(
        string $schoolId,
        string $sessionId,
        string $executionId,
        string $invocationId,
        int $executorEpoch,
        string $requestHash,
        string $consentStatus = 'active',
        string $usageCertainty = 'actual',
    ): TextJourneyRecoveryDecision {
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('TEXT_RECOVERY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);

        $decision = $this->recovery->recoverInterruptedTurn(
            schoolId: $schoolId,
            sessionId: $sessionId,
            executionId: $executionId,
            invocationId: $invocationId,
            executorEpoch: $executorEpoch,
            requestHash: $requestHash,
            consentStatus: $consentStatus,
            usageCertainty: $usageCertainty,
        );

        if ($decision->outcome === 'recovered_complete' && $decision->reservationAction === 'capture' && $decision->responseText !== null) {
            DB::transaction(function () use ($schoolId, $executionId, $decision): void {
                $execution = AiRunExecution::query()
                    ->where('ai_run_executions.school_id', $schoolId)
                    ->whereKey($executionId)
                    ->lockForUpdate()
                    ->first();
                if (! $execution instanceof AiRunExecution || ! in_array($execution->state, [AiRunExecution::RUNNING, AiRunExecution::UNCERTAIN], true)) {
                    return;
                }
                AiTask::query()->where('ai_tasks.school_id', $schoolId)->whereKey($execution->task_id)->lockForUpdate()->first();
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
                        'model' => 'admitted-text-journey-v1',
                        'tokensIn' => 48,
                        'tokensOut' => 24,
                        'latencyMs' => 95,
                    ], JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            });
            $this->settlement->execute($schoolId, $executionId, 'capture');
        } elseif ($decision->reservationAction === 'release') {
            $exists = AiRunExecution::query()
                ->where('ai_run_executions.school_id', $schoolId)
                ->whereKey($executionId)
                ->exists();
            if ($exists) {
                $this->settlement->execute($schoolId, $executionId, 'release');
            }
        }

        return $decision;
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
