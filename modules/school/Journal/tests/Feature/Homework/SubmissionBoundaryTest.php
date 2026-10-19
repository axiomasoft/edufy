<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Events\HomeworkReturned;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00 UTC'));
});

function boundaryAssignment(array $fixture, array $attributes = []): Assignment
{
    return Assignment::factory()->create([
        'school_id' => $fixture['school']->id,
        'class_subject_id' => $fixture['subject']->id,
        'class_session_id' => $fixture['session']->id,
        'student_id' => $fixture['student']->id,
        'created_by' => $fixture['teacher']->id,
        ...$attributes,
    ]);
}

it('rejects direct submission review and return by an unauthorized actor without side effects', function (string $edge, string $status, string $actor): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f, $edge, $status, $actor): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => $status, 'submitted_at' => now()]);
        $actorId = $actor === 'outsider' ? User::factory()->create()->id : $f[$actor]->id;
        $auditCount = AuditLog::query()->count();
        $eventCount = DomainEventOutbox::query()->count();
        expect(fn () => app(StateMachinePort::class)->fire(edge: $edge, subjectType: 'submission', subjectId: $submission->id, actorId: $actorId))->toThrow(LogicException::class);
        expect($submission->fresh()->status->value)->toBe($status)
            ->and($submission->fresh()->mark_id)->toBeNull()
            ->and(Mark::query()->count())->toBe(0)
            ->and(AuditLog::query()->count())->toBe($auditCount)
            ->and(DomainEventOutbox::query()->count())->toBe($eventCount);
    });
})->with([
    'student review' => ['submission.review_without_ai', 'submitted', 'student'],
    'parent review' => ['submission.review_without_ai', 'submitted', 'parent'],
    'outsider review' => ['submission.review_without_ai', 'submitted', 'outsider'],
    'student AI review' => ['submission.review_ai', 'ai_checked', 'student'],
    'outsider return' => ['submission.return', 'teacher_reviewed', 'outsider'],
    'student late return' => ['submission.return', 'late', 'student'],
]);

it('rejects return without a linked mark even by the responsible teacher', function (string $status): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f, $status): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => $status]);
        expect(fn () => app(StateMachinePort::class)->fire(edge: 'submission.return', subjectType: 'submission', subjectId: $submission->id, actorId: $f['teacher']->id))->toThrow(LogicException::class);
        expect($submission->fresh()->status->value)->toBe($status)->and(Mark::query()->count())->toBe(0);
    });
})->with(['teacher_reviewed', 'late']);

it('rejects fabricated AI completion until the AI owner can attest its result', function (?string $actor): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f, $actor): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => 'submitted', 'submitted_at' => now()]);
        expect(fn () => app(StateMachinePort::class)->fire(edge: 'submission.ai_checked', subjectType: 'submission', subjectId: $submission->id, actorId: $actor === null ? null : $f[$actor]->id, payload: ['ai_task_id' => fake()->uuid(), 'ai_feedback' => ['ok' => true]]))->toThrow(LogicException::class);
        expect($submission->fresh()->status->value)->toBe('submitted');
    });
})->with(['student', 'teacher', null]);

it('rejects incoherent assignment and submission references at the mark writer', function (string $mismatch): void {
    $f = JournalFixture::make();
    $other = in_array($mismatch, ['school', 'submission school'], true) ? JournalFixture::make() : null;
    $foreignAssignment = $other === null ? null : JournalFixture::run(fixture: $other, operation: fn (): Assignment => boundaryAssignment(fixture: $other));
    $foreignSubmission = $other === null ? null : JournalFixture::run(fixture: $other, operation: fn (): Submission => Submission::factory()->create(['school_id' => $other['school']->id, 'assignment_id' => $foreignAssignment->id, 'student_id' => $other['student']->id]));
    JournalFixture::run(fixture: $f, operation: function () use ($f, $mismatch, $foreignAssignment, $foreignSubmission): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id]);
        $assignmentId = $assignment->id;
        $submissionId = $submission->id;
        if ($mismatch === 'student') {
            $submission->update(['student_id' => User::factory()->create()->id]);
        } elseif ($mismatch === 'assignment student') {
            $assignment->update(['student_id' => User::factory()->create()->id]);
        } elseif ($mismatch === 'subject') {
            $subject = $f['subject']->replicate();
            $subject->save();
            $assignment->update(['class_subject_id' => $subject->id]);
        } elseif ($mismatch === 'pair') {
            $assignmentId = boundaryAssignment(fixture: $f)->id;
        } elseif ($mismatch === 'school') {
            $assignmentId = $foreignAssignment->id;
            $submissionId = null;
        } elseif ($mismatch === 'submission school') {
            $submissionId = $foreignSubmission->id;
        } elseif ($mismatch === 'missing assignment') {
            $assignmentId = null;
        } elseif ($mismatch === 'lesson') {
            $assignment->update(['class_session_id' => null]);
        }
        $events = DomainEventOutbox::query()->count();
        expect(fn () => app(MarkWriter::class)->record(input: new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'homework', value: '4', scaleId: $f['scale']->id, classSessionId: $f['session']->id, assignmentId: $assignmentId, submissionId: $submissionId), actorId: $f['teacher']->id))->toThrow(JournalException::class);
        expect(Mark::query()->count())->toBe(0)->and(DomainEventOutbox::query()->count())->toBe($events);
    });
})->with(['student', 'assignment student', 'subject', 'pair', 'school', 'submission school', 'missing assignment', 'lesson']);

it('allows the responsible teacher to review through the public transition boundary', function (string $status, string $edge): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f, $status, $edge): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => $status, 'submitted_at' => now()]);
        app(StateMachinePort::class)->fire(edge: $edge, subjectType: 'submission', subjectId: $submission->id, actorId: $f['teacher']->id);
        expect($submission->fresh()->status->value)->toBe('teacher_reviewed');
    });
})->with(['manual' => ['submitted', 'submission.review_without_ai'], 'AI result already stored' => ['ai_checked', 'submission.review_ai']]);

it('rejects another subjects teacher at the public review boundary', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $teacher = User::factory()->create();
        SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $teacher->id, 'position' => 'teacher']);
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => 'submitted']);
        expect(fn () => app(StateMachinePort::class)->fire(edge: 'submission.review_without_ai', subjectType: 'submission', subjectId: $submission->id, actorId: $teacher->id))->toThrow(JournalException::class);
        expect($submission->fresh()->status->value)->toBe('submitted');
    });
});

it('does not let scheduler claims mark a future assignment late', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = boundaryAssignment(fixture: $f, attributes: ['due_at' => now()->addDay()]);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id]);
        expect(fn () => app(StateMachinePort::class)->fire(edge: 'submission.mark_late', subjectType: 'submission', subjectId: $submission->id))->toThrow(LogicException::class);
        expect($submission->fresh()->status->value)->toBe('assigned');
    });
});

it('accepts coherent mark links and preserves them through a correction and a new attempt', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => 'submitted', 'submitted_at' => now()]);
        app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '4');
        $markId = $submission->fresh()->mark_id;
        $correction = app(MarkWriter::class)->correct(markId: $markId, value: '5', actorId: $f['teacher']->id);
        $corrected = Mark::query()->findOrFail($correction->id);
        expect($corrected->assignment_id)->toBe($assignment->id)->and($corrected->submission_id)->toBe($submission->id);
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $newId = app(SubmissionWriter::class)->createRetake(submissionId: $submission->id, actorId: $f['teacher']->id);
        app(SubmissionWriter::class)->submit(submissionId: $newId, studentId: $f['student']->id, contentText: 'Improved answer');
        app(ReviewAndReturn::class)->return(submissionId: $newId, actorId: $f['teacher']->id, value: '5');
        $newSubmission = Submission::query()->findOrFail($newId);
        expect($newSubmission->status->value)->toBe('returned')->and($newSubmission->assignment_id)->toBe($assignment->id)->and($newSubmission->mark_id)->not->toBe($markId);
        expect(Mark::query()->findOrFail($newSubmission->mark_id)->submission_id)->toBe($newId);
    });
});

it('rejects a return linked to a mark from another student even if the actor can grade', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => 'teacher_reviewed']);
        $mark = Mark::factory()->create(['school_id' => $f['school']->id, 'student_id' => User::factory()->create()->id, 'class_subject_id' => $f['subject']->id, 'class_session_id' => $f['session']->id, 'assignment_id' => $assignment->id, 'submission_id' => $submission->id, 'scale_id' => $f['scale']->id, 'graded_by' => $f['teacher']->id, 'mark_kind' => 'homework']);
        $submission->update(['mark_id' => $mark->id, 'reviewed_by' => $f['teacher']->id, 'reviewed_at' => now()]);
        expect(fn () => app(StateMachinePort::class)->fire(edge: 'submission.return', subjectType: 'submission', subjectId: $submission->id, actorId: $f['teacher']->id))->toThrow(LogicException::class);
        expect($submission->fresh()->status->value)->toBe('teacher_reviewed');
    });
});

it('rolls back the mark link and review when return event persistence fails', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => 'submitted', 'submitted_at' => now()]);
        $events = DomainEventOutbox::query()->count();
        $audits = AuditLog::query()->count();
        $bus = app(EventBus::class);
        app()->instance(EventBus::class, new class($bus) implements EventBus
        {
            public function __construct(private EventBus $bus) {}

            public function publish(DomainEvent $event): void
            {
                if ($event instanceof HomeworkReturned) {
                    throw new RuntimeException('return outbox unavailable');
                }
                $this->bus->publish($event);
            }
        });
        expect(fn () => app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '4'))->toThrow(RuntimeException::class, 'return outbox unavailable');
        expect($submission->fresh()->status->value)->toBe('submitted')
            ->and($submission->fresh()->mark_id)->toBeNull()->and($submission->fresh()->reviewed_by)->toBeNull()
            ->and(Mark::query()->count())->toBe(0)
            ->and(DomainEventOutbox::query()->count())->toBe($events)->and(AuditLog::query()->count())->toBe($audits);
    });
});

it('refuses to copy inconsistent legacy links into a mark correction', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => User::factory()->create()->id]);
        $legacy = Mark::factory()->create(['school_id' => $f['school']->id, 'student_id' => $f['student']->id, 'class_subject_id' => $f['subject']->id, 'class_session_id' => $f['session']->id, 'assignment_id' => $assignment->id, 'submission_id' => $submission->id, 'scale_id' => $f['scale']->id, 'graded_by' => $f['teacher']->id, 'mark_kind' => 'homework']);
        expect(fn () => app(MarkWriter::class)->correct(markId: $legacy->id, value: '5', actorId: $f['teacher']->id))->toThrow(JournalException::class);
        expect(Mark::query()->count())->toBe(1)->and(Mark::query()->where('corrects_mark_id', $legacy->id)->count())->toBe(0);
    });
});

it('rejects an actor spoofed in the return payload even when a coherent mark is present', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $assignment = boundaryAssignment(fixture: $f);
        $submission = Submission::factory()->create(['school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'student_id' => $f['student']->id, 'status' => 'teacher_reviewed']);
        $mark = app(MarkWriter::class)->record(input: new MarkInput(studentId: $f['student']->id, classSubjectId: $f['subject']->id, kind: 'homework', value: '4', scaleId: $f['scale']->id, classSessionId: $f['session']->id, assignmentId: $assignment->id, submissionId: $submission->id), actorId: $f['teacher']->id);
        $submission->update(['mark_id' => $mark->id, 'reviewed_by' => $f['teacher']->id, 'reviewed_at' => now()]);
        expect(fn () => app(StateMachinePort::class)->fire(edge: 'submission.return', subjectType: 'submission', subjectId: $submission->id, actorId: $f['student']->id, payload: ['_actor_id' => $f['teacher']->id, 'mark_id' => $mark->id]))->toThrow(LogicException::class);
        expect($submission->fresh()->status->value)->toBe('teacher_reviewed');
        app(StateMachinePort::class)->fire(edge: 'submission.return', subjectType: 'submission', subjectId: $submission->id, actorId: $f['teacher']->id);
        expect($submission->fresh()->status->value)->toBe('returned');
    });
});
