<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Infrastructure\Detectors\WithdrawnSubjectActiveRunDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Journal\Application\Homework\CancelAiCheckForSubmission;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 44', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(WithdrawnSubjectActiveRunDetector::class)->taskIds()))->toBe([]);
    });

    it('detector returns active runs whose submission withdrew the AI link', function (): void {
        $fixture = JournalFixture::make();
        $subjectId = (string) Str::uuid7();

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $subjectId): void {
            $task = aiCreateTask(schoolId: $fixture['school']->id, attributes: [
                'agent_code' => AgentCode::HomeworkCheck->value,
                'status' => AiTaskStatus::AwaitingConfirmation->value,
                'subject_type' => 'jrn_submissions',
                'subject_id' => $subjectId,
            ]);
            $assignment = Assignment::factory()->create([
                'school_id' => $fixture['school']->id,
                'class_subject_id' => $fixture['subject']->id,
                'class_id' => $fixture['class']->id,
                'student_id' => null,
                'study_group_id' => null,
            ]);
            Submission::factory()->create([
                'id' => $subjectId,
                'school_id' => $fixture['school']->id,
                'assignment_id' => $assignment->id,
                'student_id' => $fixture['student']->id,
                'status' => 'ai_checked',
                'ai_task_id' => null,
            ]);

            expect(aiRunDetector(fn () => app(WithdrawnSubjectActiveRunDetector::class)->taskIds()))->toBe([$task->id]);
        });
    });

    it('cancels an active AI run when the submission owner withdraws the link', function (): void {
        $fixture = JournalFixture::make();
        $subjectId = (string) Str::uuid7();

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $subjectId): void {
            $task = aiCreateTask(schoolId: $fixture['school']->id, attributes: [
                'agent_code' => AgentCode::HomeworkCheck->value,
                'status' => AiTaskStatus::AwaitingConfirmation->value,
                'subject_type' => 'jrn_submissions',
                'subject_id' => $subjectId,
            ]);
            $assignment = Assignment::factory()->create([
                'school_id' => $fixture['school']->id,
                'class_subject_id' => $fixture['subject']->id,
                'class_id' => $fixture['class']->id,
                'student_id' => null,
                'study_group_id' => null,
            ]);
            Submission::factory()->create([
                'id' => $subjectId,
                'school_id' => $fixture['school']->id,
                'assignment_id' => $assignment->id,
                'student_id' => $fixture['student']->id,
                'status' => 'ai_checked',
                'ai_task_id' => $task->id,
            ]);

            app(CancelAiCheckForSubmission::class)->execute(submissionId: $subjectId);

            expect($task->fresh()->status)->toBe(AiTaskStatus::Cancelled)
                ->and(aiRunDetector(fn () => app(WithdrawnSubjectActiveRunDetector::class)->taskIds()))->toBe([]);
        });
    });
});
