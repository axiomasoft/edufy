<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Runtime\BindManagedRuntime;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP08RuntimeWitnesses;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('recovers an uncertain execution into a single terminal captured state without inside-transaction HTTP or duplicate settlement', function (): void {
    $school = aiLifecycleSchool();
    $reservationId = (string) Str::uuid7();
    $witness = new SyntheticP08RuntimeWitnesses;
    app()->instance(ManagedRuntimePort::class, $witness);



    // Simulate provider transport drop after dispatch so ExecuteRunExecution transitions task -> Running and execution -> UNCERTAIN.
    app()->instance(LlmPort::class, new class implements LlmPort
    {
        public function complete(string $prompt, array $options = []): LlmResult
        {
            throw new RuntimeException('provider_transport_dropped_mid_flight');
        }
    });

    $handle = aiRunAgent(aiRunRequest(
        schoolId: $school->id,
        agentCode: AgentCode::HomeworkCheck->value,
        subjectType: 'jrn_submissions',
    ));

    aiInSchool($school->id, function () use ($school, $handle, $witness): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->where('task_id', $handle->taskId)->firstOrFail();

        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);

        expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->firstOrFail()->state)
            ->toBe(AiRunExecution::UNCERTAIN)
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->whereKey($handle->taskId)->firstOrFail()->status)
            ->toBe(AiTaskStatus::Running);

        // Inside-transaction recovery call must fail closed before touching runtime/commerce.
        DB::transaction(function () use ($school, $execution): void {
            expect(fn () => app(BindManagedRuntime::class)->recoverExecution(
                schoolId: $school->id,
                executionId: $execution->id,
                invocationId: 'inv-1',
                executorEpoch: 2,
                requestHash: 'hash-ok',
            ))->toThrow(DomainException::class, 'MANAGED_OUTCOME_RECOVERY_REQUIRES_NO_TRANSACTION');
        });

        // Unknown outcome retains reservation and leaves execution UNCERTAIN.
        $unknown = app(BindManagedRuntime::class)->recoverExecution(
            schoolId: $school->id,
            executionId: $execution->id,
            invocationId: 'inv-unknown',
            executorEpoch: 2,
            requestHash: 'hash-ok',
        );
        expect($unknown->reservationAction)->toBe('retain')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->firstOrFail()->state)
            ->toBe(AiRunExecution::UNCERTAIN);

        // Configure actual completed outcome and recover it once.
        $witness->configureOutcome(
            invocationId: 'inv-1',
            stage: 'complete',
            certainty: 'actual',
            requestHash: 'hash-ok',
            responseText: json_encode([
                'preview' => [
                    'ai_feedback' => [['task' => 1, 'comment' => 'Recovered solution check.']],
                    'ai_suggested_value' => '5',
                    'ai_confidence' => 0.95,
                ],
            ], JSON_THROW_ON_ERROR),
            reservationAction: 'capture',
            fencedEpoch: 2,
        );

        $recovered = app(BindManagedRuntime::class)->recoverExecution(
            schoolId: $school->id,
            executionId: $execution->id,
            invocationId: 'inv-1',
            executorEpoch: 2,
            requestHash: 'hash-ok',
        );

        expect($recovered->stage)->toBe('complete')
            ->and($recovered->reservationAction)->toBe('capture')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->firstOrFail()->state)
            ->toBe(AiRunExecution::PUBLISHED)
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->whereKey($handle->taskId)->firstOrFail()->status)
            ->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->where('task_id', $handle->taskId)->exists())
            ->toBeFalse();
    });
});
