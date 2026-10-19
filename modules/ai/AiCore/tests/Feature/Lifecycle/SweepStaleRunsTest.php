<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Run\CancelAgentRun;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\LlmPort;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedAiTaskLifecycle();
    $llm = Mockery::mock(LlmPort::class);
    $llm->shouldNotReceive('complete');
    app()->instance(LlmPort::class, $llm);
    $commerce = Mockery::mock(CommerceReservations::class);
    foreach (['reserve', 'capture', 'release', 'status'] as $method) {
        $commerce->shouldNotReceive($method);
    }
    app()->instance(CommerceReservations::class, $commerce);
});

afterEach(fn () => app(TenantContext::class)->clear());

function sweepExecution(string $schoolId, AiTask $task, string $state = AiRunExecution::RUNNING, ?string $startedAt = null): AiRunExecution
{
    return aiInSchool($schoolId, fn (): AiRunExecution => AiRunExecution::query()->create([
        'school_id' => $schoolId, 'task_id' => $task->id, 'agent_code' => $task->agent_code,
        'prompt' => 'retained private prompt', 'state' => $state,
        'started_at' => $startedAt ?? now()->subMinutes(30)->toIso8601String(),
        'result' => $state === AiRunExecution::READY ? ['text' => '{"preview":"private"}'] : null,
    ]));
}

it('retains a stale provider outcome as uncertain and keeps the active subject slot on re-sweep', function (): void {
    $school = aiLifecycleSchool();
    $subjectId = (string) Str::uuid7();
    $task = aiCreateTask(schoolId: $school->id, attributes: ['status' => AiTaskStatus::Running,
        'started_at' => now()->subMinutes(30), 'subject_type' => 'jrn_submissions', 'subject_id' => $subjectId]);
    $execution = sweepExecution($school->id, $task);
    aiInSchool($school->id, fn () => expect(app(AgentTaskReader::class)->isCancellable($task->id))->toBeFalse());
    $job = app(SweepStaleRunsJob::class);
    expect($job->sweep(schoolId: $school->id))->toBe(1)->and($job->sweep(schoolId: $school->id))->toBe(0);
    aiInSchool($school->id, function () use ($school, $task, $execution): void {
        $saved = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id);
        $current = AiTask::query()->findOrFail($task->id);
        expect($saved->state)->toBe(AiRunExecution::UNCERTAIN)->and($saved->reason)->toBe('stale_worker_operator_needed')
            ->and($current->status)->toBe(AiTaskStatus::Running)->and($current->error)->toBeNull()->and($current->finished_at)->toBeNull();
        expect(app(AgentTaskReader::class)->isCancellable($task->id))->toBeFalse();
        expect(fn () => app(CancelAgentRun::class)->execute(taskId: $task->id))
            ->toThrow(LogicException::class, 'Unknown provider outcome');
        foreach (['task.fail', 'task.timeout'] as $edge) {
            expect(fn () => app(StateMachinePort::class)->fire(edge: $edge, subjectType: 'ai_task', subjectId: $task->id, payload: ['error' => 'timeout']))
                ->toThrow(LogicException::class, 'Guard отклонил переход.');
        }
    });
    $retry = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::HomeworkCheck->value,
        subjectType: 'jrn_submissions', subjectId: $subjectId));
    expect($retry->taskId)->toBe($task->id)->and($retry->reused)->toBeTrue();
});

it('retains legacy paid work without an execution marker for an operator', function (): void {
    $school = aiLifecycleSchool();
    $task = aiCreateTask(schoolId: $school->id, attributes: ['status' => AiTaskStatus::Running, 'started_at' => now()->subMinutes(30),
        'credits_cost' => '1.0000', 'credit_account_id' => (string) Str::uuid7()]);
    Log::spy();
    expect(app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id))->toBe(0);
    Log::shouldHaveReceived('warning')->once()->with('Stale AI tasks without execution retained for operator review.', ['school_id' => $school->id, 'count' => 1]);
    aiInSchool($school->id, fn () => expect(AiTask::query()->findOrFail($task->id)->status)->toBe(AiTaskStatus::Running));
});

it('leaves uncertain capture and capture-confirmed local finalization intact', function (string $outcome): void {
    $school = aiLifecycleSchool();
    $reservation = (string) Str::uuid7();
    $task = aiCreateTask(schoolId: $school->id, attributes: ['status' => AiTaskStatus::Running, 'started_at' => now()->subMinutes(30),
        'credits_cost' => '1.0000', 'reservation_id' => $reservation]);
    $execution = sweepExecution($school->id, $task, AiRunExecution::READY);
    aiInSchool($school->id, function () use ($school, $task, $reservation, $outcome): void {
        AiRunIntent::query()->create(['school_id' => $school->id, 'task_id' => $task->id, 'agent_code' => $task->agent_code,
            'account_ref' => 'school:'.$school->id, 'amount_minor' => 10000, 'operation_id' => (string) Str::uuid7(),
            'state' => $outcome === 'confirmed' ? 'captured' : AiRunIntent::RESERVED, 'reservation_id' => $reservation,
            'settlement_action' => 'capture', 'settlement_operation_id' => (string) Str::uuid7(), 'settlement_outcome' => $outcome]);
    });
    expect(app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id))->toBe(0);
    aiInSchool($school->id, function () use ($school, $task, $execution, $outcome): void {
        expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id)->state)->toBe(AiRunExecution::READY)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->settlement_outcome)->toBe($outcome)
            ->and(AiTask::query()->findOrFail($task->id)->status)->toBe(AiTaskStatus::Running)
            ->and(app(AgentTaskReader::class)->isCancellable($task->id))->toBeFalse();
    });
})->with(['unknown', 'confirmed']);

it('leaves a freshly claimed execution and month-old awaiting confirmation untouched', function (): void {
    $school = aiLifecycleSchool();
    $task = aiCreateTask(schoolId: $school->id, attributes: ['status' => AiTaskStatus::Running, 'started_at' => now()->subMinutes(30)]);
    $execution = sweepExecution($school->id, $task, startedAt: now()->toIso8601String());
    $waiting = aiCreateTask(schoolId: $school->id, attributes: ['status' => AiTaskStatus::AwaitingConfirmation, 'started_at' => now()->subDays(30)]);
    expect(app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id))->toBe(0);
    aiInSchool($school->id, function () use ($school, $waiting, $execution): void {
        expect(app(AgentTaskReader::class)->isCancellable($waiting->id))->toBeTrue()
            ->and(AiTask::query()->findOrFail($waiting->id)->status)->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id)->state)->toBe(AiRunExecution::RUNNING);
    });
});

it('confines a sweep to the named school and the explicit console branch needs no school directory', function (): void {
    $school = aiLifecycleSchool();
    $foreignSchool = aiLifecycleSchool();
    $task = aiCreateTask(schoolId: $foreignSchool->id, attributes: ['status' => AiTaskStatus::Running, 'started_at' => now()->subMinutes(30)]);
    $execution = sweepExecution($foreignSchool->id, $task);
    expect(app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id))->toBe(0);
    aiInSchool($foreignSchool->id, fn () => expect(AiRunExecution::query()->where('ai_run_executions.school_id', $foreignSchool->id)->findOrFail($execution->id)->state)->toBe(AiRunExecution::RUNNING));
    expect(app(TenantContext::class)->runFor(TenantKey::platform(), fn () => Artisan::call('ai:tasks:sweep', ['schoolId' => $school->id])))->toBe(0);
    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SweepStaleRunsJob::class)->sweep()))
        ->toThrow(InvalidArgumentException::class, 'explicit school');
});
