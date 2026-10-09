<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Domain\Models\DomainEventOutbox;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedAiTaskLifecycle();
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

        aiInSchool(schoolId: $school->id, operation: function () use ($handle): void {
            $event = DomainEventOutbox::query()->where('name', 'aicore.task.awaiting_confirmation')->firstOrFail();
            expect($event->payload['task_id'])->toBe($handle->taskId)
                ->and(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::AwaitingConfirmation);
        });
    });

    it('publishes completed events when a run finishes', function (): void {
        $school = aiLifecycleSchool();
        $teacher = User::factory()->create();
        $handle = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
        ));

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(ConfirmAgentRun::class)->confirm(taskId: $handle->taskId, actorId: $teacher->id),
        );

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(DomainEventOutbox::query()->where('name', 'aicore.task.completed')->count())->toBe(1),
        );
    });

    it('publishes failed events when a stale run times out', function (): void {
        $school = aiLifecycleSchool();
        aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Running->value,
            'started_at' => now()->subMinutes(30),
            'subject_type' => 'lsn_lessons',
            'subject_id' => (string) Str::uuid7(),
        ]);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id),
        );

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect(DomainEventOutbox::query()->where('name', 'aicore.task.failed')->count())->toBe(1),
        );
    });
});
