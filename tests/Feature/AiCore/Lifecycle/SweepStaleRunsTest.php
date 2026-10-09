<?php

declare(strict_types=1);

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Edufy\Kernel\Tenancy\TenantContext;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiTaskLifecycle sweep', function (): void {
    it('fails stale running tasks, frees the slot, and ignores re-sweep', function (): void {
        $school = aiLifecycleSchool();
        $subjectId = (string) Str::uuid7();
        $stale = aiCreateTask(schoolId: $school->id, attributes: [
            'status' => AiTaskStatus::Running->value,
            'started_at' => now()->subMinutes(30),
            'subject_type' => 'jrn_submissions',
            'subject_id' => $subjectId,
        ]);

        $job = app(SweepStaleRunsJob::class);
        $first = aiInSchool(
            schoolId: $school->id,
            operation: fn (): int => $job->sweep(schoolId: $school->id),
        );
        $second = aiInSchool(
            schoolId: $school->id,
            operation: fn (): int => $job->sweep(schoolId: $school->id),
        );

        expect($first)->toBe(1)
            ->and($second)->toBe(0);

        aiInSchool(schoolId: $school->id, operation: function () use ($stale): void {
            expect($stale->fresh()->status)->toBe(AiTaskStatus::Failed)
                ->and($stale->fresh()->error)->toBe('timeout');
        });

        $replacement = aiRunAgent(aiRunRequest(
            schoolId: $school->id,
            agentCode: AgentCode::HomeworkCheck->value,
            subjectType: 'jrn_submissions',
            subjectId: $subjectId,
        ));

        expect($replacement->taskId)->not->toBe($stale->id)
            ->and($replacement->reused)->toBeFalse();
    });

    it('leaves month-old awaiting_confirmation tasks untouched', function (): void {
        $school = aiLifecycleSchool();
        $waiting = aiCreateTask(schoolId: $school->id, attributes: [
            'agent_code' => AgentCode::HomeworkCheck->value,
            'status' => AiTaskStatus::AwaitingConfirmation->value,
            'started_at' => now()->subDays(30),
            'created_at' => now()->subDays(30),
            'subject_type' => 'jrn_submissions',
            'subject_id' => (string) Str::uuid7(),
        ]);

        $swept = aiInSchool(
            schoolId: $school->id,
            operation: fn (): int => app(SweepStaleRunsJob::class)->sweep(schoolId: $school->id),
        );

        expect($swept)->toBe(0);

        aiInSchool(
            schoolId: $school->id,
            operation: fn () => expect($waiting->fresh()->status)->toBe(AiTaskStatus::AwaitingConfirmation),
        );
    });
});
