<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Journal\Application\Detectors\AiConfirmedMarkDetector;
use Journal\Application\Ports\Ai\HomeworkIntegrityScan;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\ScriptedAgentTasks;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC')));
afterEach(fn () => app(TenantContext::class)->clear());

it('keeps a populated attested mark clean and refuses an unconfirmed owner fact before writing', function (): void {
    $fixture = JournalFixture::make();
    JournalFixture::run($fixture, function () use ($fixture): void {
        $task = (string) Str::uuid7();
        expect(fn () => app(MarkWriter::class)->recordAiConfirmed(JournalFixture::input($fixture), $fixture['teacher']->id, $task))
            ->toThrow(CapabilityUnavailable::class);
        ScriptedAgentTasks::bind();
        app()->forgetInstance(MarkWriter::class);
        expect(fn () => app(MarkWriter::class)->recordAiConfirmed(JournalFixture::input($fixture), $fixture['teacher']->id, $task))
            ->toThrow(JournalException::class);
        expect(Mark::query()->count())->toBe(0);
        ScriptedAgentTasks::bind($task);
        app()->forgetInstance(MarkWriter::class);
        $mark = app(MarkWriter::class)->recordAiConfirmed(JournalFixture::input($fixture), $fixture['teacher']->id, $task);
        expect(app(AiConfirmedMarkDetector::class)->markIds())->toBe([])
            ->and(app(HomeworkIntegrityScan::class)->aiConfirmedMarksWithTask())->toBe([['id' => $mark->id, 'ai_task_id' => $task]]);
    });
});

it('finds imported unconfirmed marks and retains exact returned submission task pairs only in the current school', function (): void {
    $fixture = JournalFixture::make();
    $foreign = JournalFixture::make();
    JournalFixture::run($fixture, function () use ($fixture): void {
        $task = (string) Str::uuid7();
        ScriptedAgentTasks::bind();
        // Inject the original invalid history; normal writes above refuse an unconfirmed AI fact.
        $mark = Mark::withoutEvents(fn () => Mark::factory()->create([
            'school_id' => $fixture['school']->id, 'student_id' => $fixture['student']->id,
            'class_subject_id' => $fixture['subject']->id, 'class_session_id' => $fixture['session']->id,
            'term_id' => $fixture['term']->id, 'scale_id' => $fixture['scale']->id,
            'source' => 'ai_confirmed', 'ai_task_id' => $task,
        ]));
        $assignment = Assignment::factory()->create([
            'school_id' => $fixture['school']->id, 'class_subject_id' => $fixture['subject']->id,
            'class_id' => $fixture['class']->id, 'student_id' => null, 'study_group_id' => null,
        ]);
        $submission = Submission::withoutEvents(fn () => Submission::factory()->create([
            'school_id' => $fixture['school']->id, 'assignment_id' => $assignment->id,
            'student_id' => $fixture['student']->id, 'status' => 'returned', 'ai_task_id' => $task, 'mark_id' => $mark->id,
        ]));
        $scan = app(HomeworkIntegrityScan::class);
        expect(app(AiConfirmedMarkDetector::class)->markIds())->toBe([$mark->id])
            ->and($scan->aiConfirmedMarksWithTask())->toBe([['id' => $mark->id, 'ai_task_id' => $task]])
            ->and($scan->returnedSubmissionsWithTask())->toBe([['id' => $submission->id, 'ai_task_id' => $task]])
            ->and($scan->brokenAiConfirmedMarkIds())->toBe([$mark->id])
            ->and($scan->returnedSubmissionIdsMissingMark())->toBe([]);
        $missing = Submission::withoutEvents(fn () => Submission::factory()->create([
            'school_id' => $fixture['school']->id, 'assignment_id' => $assignment->id,
            'student_id' => $fixture['student']->id, 'attempt' => 2, 'status' => 'returned', 'mark_id' => null,
        ]));
        expect($scan->returnedSubmissionIdsMissingMark())->toBe([$missing->id]);
    });
    JournalFixture::run($foreign, function (): void {
        expect(app(AiConfirmedMarkDetector::class)->markIds())->toBe([])
            ->and(app(HomeworkIntegrityScan::class)->aiConfirmedMarksWithTask())->toBe([])
            ->and(app(HomeworkIntegrityScan::class)->returnedSubmissionsWithTask())->toBe([])
            ->and(app(HomeworkIntegrityScan::class)->brokenAiConfirmedMarkIds())->toBe([])
            ->and(app(HomeworkIntegrityScan::class)->returnedSubmissionIdsMissingMark())->toBe([]);
    });
});
