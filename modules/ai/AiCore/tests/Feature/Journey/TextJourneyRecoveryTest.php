<?php

declare(strict_types=1);

use AiCore\Application\Journey\QualifyTextJourneySafetyAndRecovery;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('recovers an interrupted text turn execution on guarded PG16, holds unknown usage, and settles capture once on actual completion', function (): void {
    $school = aiLifecycleSchool();
    $witness = new SyntheticP09TextJourneyWitnesses;
    app()->instance(TextJourneyRecoveryPort::class, $witness);

    app()->instance(LlmPort::class, new class implements LlmPort
    {
        public function complete(string $prompt, array $options = []): LlmResult
        {
            throw new RuntimeException('text_journey_provider_timeout_after_dispatch');
        }
    });

    $handle = aiRunAgent(aiRunRequest(
        schoolId: $school->id,
        agentCode: AgentCode::HomeworkCheck->value,
        subjectType: 'jrn_submissions',
    ));

    aiInSchool($school->id, function () use ($school, $handle): void {
        $execution = AiRunExecution::query()
            ->where('ai_run_executions.school_id', $school->id)
            ->where('task_id', $handle->taskId)
            ->firstOrFail();

        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);

        expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->firstOrFail()->state)
            ->toBe(AiRunExecution::UNCERTAIN);

        $service = app(QualifyTextJourneySafetyAndRecovery::class);

        // Unknown usage certainty retains reservation and keeps execution UNCERTAIN
        $held = $service->recoverTurnExecution(
            schoolId: $school->id,
            sessionId: 'sess-rec-pg16',
            executionId: $execution->id,
            invocationId: 'inv-rec-1',
            executorEpoch: 2,
            requestHash: 'hash-rec-1',
            consentStatus: 'active',
            usageCertainty: 'unknown',
        );

        expect($held->outcome)->toBe('unknown_usage_held')
            ->and($held->reservationAction)->toBe('hold_reconcile')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->firstOrFail()->state)
            ->toBe(AiRunExecution::UNCERTAIN);

        // Actual completed certainty transitions execution -> PUBLISHED and settles reservation capture
        $recovered = $service->recoverTurnExecution(
            schoolId: $school->id,
            sessionId: 'sess-rec-pg16',
            executionId: $execution->id,
            invocationId: 'inv-rec-1',
            executorEpoch: 2,
            requestHash: 'hash-rec-1',
            consentStatus: 'active',
            usageCertainty: 'actual',
        );

        expect($recovered->outcome)->toBe('recovered_complete')
            ->and($recovered->reservationAction)->toBe('capture')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->firstOrFail()->state)
            ->toBe(AiRunExecution::PUBLISHED)
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->whereKey($handle->taskId)->firstOrFail()->status)
            ->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->where('task_id', $handle->taskId)->exists())
            ->toBeFalse();
    });
});
