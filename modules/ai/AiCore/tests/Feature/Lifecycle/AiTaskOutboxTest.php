<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiTaskLifecycle outbox', function (): void {
    it('publishes awaiting_confirmation events together with the transition', function (): void {
        $school = aiLifecycleSchool();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $event = DB::table('carrier_outbox')->where('name', 'aicore.task.awaiting_confirmation')->firstOrFail();
            expect(json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR)['task_id'])->toBe($handle->taskId)
                ->and(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::AwaitingConfirmation);
        });
    });

    it('publishes completed events when a run finishes', function (): void {
        $school = aiLifecycleSchool();
        $teacher = UserRef::create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            initiatedBy: $teacher->id,
        ));
        $handle = aiExecuteQueuedRun(schoolId: $school->id, handle: $handle);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(ConfirmAgentRun::class)->confirm(taskId: $handle->taskId, actorId: $teacher->id),
        );

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(DB::table('carrier_outbox')->where('name', 'aicore.task.completed')->count())->toBe(1),
        );
    });

    it('does not publish a failure fact for an unknown stale provider outcome', function (): void {
        $school = aiLifecycleSchool();
        $task = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Running->value,
            'started_at' => now()->subMinutes(30),
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: function () use ($school, $task): void {
                AiRunExecution::query()->create(['school_id' => $school->id, 'task_id' => $task->id, 'agent_code' => $task->agent_code,
                    'prompt' => 'retained private prompt', 'state' => AiRunExecution::RUNNING, 'started_at' => now()->subMinutes(30)]);
                expect(app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id))->toBe(1);
            },
        );

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(DB::table('carrier_outbox')->where('name', 'aicore.task.failed')->count())->toBe(0)
                ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe(AiRunExecution::UNCERTAIN),
        );
    });
});
