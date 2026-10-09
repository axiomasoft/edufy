<?php

declare(strict_types=1);

use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Infrastructure\Detectors\AtomicHomeworkMarkDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Edufy\Kernel\Tenancy\TenantContext;
use Tests\Feature\Journal\Marks\JournalFixture;

require_once __DIR__.'/../Lifecycle/support.php';

uses(RefreshDatabase::class)->group('AiCoreInvariants');

beforeEach(function (): void {
    seedAiTaskLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('AiCoreInvariants inv 20', function (): void {
    it('detector returns zero on a clean database slice', function (): void {
        expect(aiRunDetector(fn () => app(AtomicHomeworkMarkDetector::class)->submissionIds()))->toBe([])
            ->and(aiRunDetector(fn () => app(AtomicHomeworkMarkDetector::class)->markIds()))->toBe([]);
    });

    it('detector returns returned submissions without marks and broken ai_confirmed pairs', function (): void {
        $fixture = JournalFixture::make();

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
            $task = aiCreateTask(schoolId: $fixture['school']->id, attributes: [
                'status' => AiTaskStatus::Completed->value,
            ]);
            $assignment = Assignment::factory()->create([
                'school_id' => $fixture['school']->id,
                'class_subject_id' => $fixture['subject']->id,
                'class_id' => $fixture['class']->id,
                'student_id' => null,
                'study_group_id' => null,
            ]);
            $submission = Submission::factory()->create([
                'school_id' => $fixture['school']->id,
                'assignment_id' => $assignment->id,
                'student_id' => $fixture['student']->id,
                'status' => 'returned',
                'mark_id' => null,
                'ai_task_id' => $task->id,
            ]);
            $brokenMark = Mark::withoutEvents(fn () => Mark::factory()->create([
                'school_id' => $fixture['school']->id,
                'student_id' => $fixture['student']->id,
                'class_subject_id' => $fixture['subject']->id,
                'class_session_id' => $fixture['session']->id,
                'term_id' => $fixture['term']->id,
                'scale_id' => $fixture['scale']->id,
                'source' => 'ai_confirmed',
                'ai_task_id' => $task->id,
                'submission_id' => $submission->id,
            ]));

            expect(aiRunDetector(fn () => app(AtomicHomeworkMarkDetector::class)->submissionIds()))->toBe([$submission->id])
                ->and(aiRunDetector(fn () => app(AtomicHomeworkMarkDetector::class)->markIds()))->toBe([$brokenMark->id]);
        });
    });
});
