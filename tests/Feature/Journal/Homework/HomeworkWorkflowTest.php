<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\StudentEnrollment;
use Database\Seeders\SetDefinitionsSeeder;
use Files\Contracts\AttachFile;
use Files\Domain\Models\File;
use Identity\Domain\Models\User;
use Journal\Application\Homework\RequestAiCheckAction;
use Journal\Application\Homework\ReviewAndReturnAction;
use Journal\Application\Jobs\MarkOverdueSubmissionsJob;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkData;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\AuditLog;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use Tests\Feature\Journal\Marks\JournalFixture;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
});

function issueHomework(array $fixture, array $attributes = []): string
{
    return JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $attributes): string {
        $assignment = app(AssignmentWriter::class)->issue(attributes: [
            'class_subject_id' => $fixture['subject']->id,
            'class_id' => $fixture['class']->id,
            'source' => 'teacher',
            'description' => 'Решить задачи 1–3.',
            ...$attributes,
        ], actorId: $fixture['teacher']->id);

        return $assignment->id;
    });
}

it('issues one assigned submission per active class recipient and publishes an outbox event', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $second = User::factory()->create();
        StudentEnrollment::factory()->create([
            'school_id' => $f['school']->id,
            'class_id' => $f['class']->id,
            'student_id' => $second->id,
            'enrolled_at' => '2026-09-01',
        ]);
    });
    $assignmentId = issueHomework(fixture: $f);

    JournalFixture::run(fixture: $f, operation: function () use ($assignmentId): void {
        expect(Submission::query()->where('assignment_id', $assignmentId)->where('status', 'assigned')->count())->toBe(2)
            ->and(DomainEventOutbox::query()->where('name', 'journal.homework.issued')->get()->contains(
                fn (DomainEventOutbox $event): bool => $event->payload['assignment_id'] === $assignmentId,
            ))->toBeTrue();
    });
});

it('issues one assigned submission per active study-group member', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        $second = User::factory()->create();
        StudentEnrollment::factory()->create(['school_id' => $f['school']->id, 'class_id' => $f['class']->id, 'student_id' => $second->id, 'enrolled_at' => '2026-09-01']);
        $group = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['year']->id, 'class_id' => $f['class']->id]);
        ClassGroupMember::factory()->create(['school_id' => $f['school']->id, 'group_id' => $group->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-01']);
        ClassGroupMember::factory()->create(['school_id' => $f['school']->id, 'group_id' => $group->id, 'student_id' => $second->id, 'joined_at' => '2026-09-01']);
        $subject = ClassSubject::factory()->create(['school_id' => $f['school']->id, 'class_id' => null, 'group_id' => $group->id, 'teacher_id' => $f['teacher']->id, 'scale_id' => $f['scale']->id, 'discipline_id' => $f['subject']->discipline_id]);
        $assignment = app(AssignmentWriter::class)->issue(attributes: ['class_subject_id' => $subject->id, 'study_group_id' => $group->id, 'source' => 'teacher', 'description' => 'Для учебной группы.'], actorId: $f['teacher']->id);

        expect(Submission::query()->where('assignment_id', $assignment->id)->where('status', 'assigned')->count())->toBe(2);
    });
});

it('uses the explicit degradation behaviour for all AI modes without losing a submission', function (string $mode, string $expectedStatus): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId, $mode, $expectedStatus): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: $mode);
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id, contentText: 'Ответ');

        expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe($expectedStatus);
        if ($mode === 'on_teacher_request') {
            expect(fn () => app(RequestAiCheckAction::class)->request(submissionId: $submission->id, actorId: $f['teacher']->id))->toThrow(JournalException::class);
        }
        if ($mode === 'auto_on_submit') {
            expect(AuditLog::query()->where('action', 'journal.homework.ai_unavailable')->where('object_id', $submission->id)->count())->toBe(1);
        }
    });
})->with([
    'off' => ['off', 'submitted'],
    'teacher-request' => ['on_teacher_request', 'submitted'],
    'auto' => ['auto_on_submit', 'submitted'],
]);

it('returns a reviewed submission with its manual mark in one transaction and writes both events to outbox', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        $file = File::factory()->create(['school_id' => $f['school']->id, 'uploaded_by' => $f['student']->id]);
        app(AttachFile::class)->attach(fileId: $file->id, attachableType: Submission::class, attachableId: $submission->id);
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id);
        app(ReviewAndReturnAction::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '5', feedback: 'Верно.');

        $returned = Submission::query()->findOrFail($submission->id);
        $mark = Mark::query()->findOrFail($returned->mark_id);
        expect($returned->status->value)->toBe('returned')
            ->and($mark->mark_kind->value)->toBe('homework')
            ->and($mark->assignment_id)->toBe($assignmentId)
            ->and($mark->submission_id)->toBe($submission->id)
            ->and($file->fresh()->retention_hold_reason)->toBe('academic_archive')
            ->and($file->fresh()->retention_hold_until)->not->toBeNull()
            ->and(DomainEventOutbox::query()->where('name', 'journal.homework.returned')->get()->contains(
                fn (DomainEventOutbox $event): bool => $event->payload['mark_id'] === $mark->id,
            ))->toBeTrue();
    });
});

it('holds an attachment added after a submission is returned', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);

    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id);
        app(ReviewAndReturnAction::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '5');

        $lateFile = File::factory()->create(['school_id' => $f['school']->id, 'uploaded_by' => $f['student']->id]);
        app(AttachFile::class)->attach(fileId: $lateFile->id, attachableType: Submission::class, attachableId: $submission->id);

        expect($lateFile->fresh()->retention_hold_reason)->toBe('academic_archive')
            ->and($lateFile->fresh()->retention_hold_until)->not->toBeNull();
    });
});

it('rolls back the return transition when mark recording fails', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        $file = File::factory()->create(['school_id' => $f['school']->id, 'uploaded_by' => $f['student']->id]);
        app(AttachFile::class)->attach(fileId: $file->id, attachableType: Submission::class, attachableId: $submission->id);
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id);
        app()->instance(MarkWriter::class, new class implements MarkWriter
        {
            public function record(MarkInput $input, string $actorId): MarkData
            {
                throw new JournalException('Имитация сбоя INSERT оценки.');
            }

            public function correct(string $markId, string $value, string $actorId, ?string $comment = null): MarkData
            {
                throw new JournalException('Не используется.');
            }

            public function effective(array $rootIds): array
            {
                return [];
            }
        });
        expect(fn () => app(ReviewAndReturnAction::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '5'))->toThrow(JournalException::class);

        expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe('submitted')
            ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse()
            ->and($file->fresh()->retention_hold_reason)->toBeNull();
    });
});

it('moves only overdue assigned submissions to late and does so idempotently', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f, attributes: ['due_at' => now()->subMinute()]);
    $submissionId = JournalFixture::run(fixture: $f, operation: fn (): string => Submission::query()->where('assignment_id', $assignmentId)->firstOrFail()->id);
    $job = new MarkOverdueSubmissionsJob(schoolId: $f['school']->id, submissionIds: [$submissionId]);
    $job->handle(machine: app(StateMachinePort::class), tenant: app(TenantContext::class));
    $job->handle(machine: app(StateMachinePort::class), tenant: app(TenantContext::class));

    JournalFixture::run(fixture: $f, operation: function () use ($submissionId): void {
        expect(Submission::query()->findOrFail($submissionId)->status->value)->toBe('late');
    });
});

it('accepts a late submission after the deadline and preserves its late timestamp', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f, attributes: ['due_at' => now()->subMinute()]);
    $submissionId = JournalFixture::run(fixture: $f, operation: fn (): string => Submission::query()->where('assignment_id', $assignmentId)->firstOrFail()->id);
    (new MarkOverdueSubmissionsJob(schoolId: $f['school']->id, submissionIds: [$submissionId]))->handle(machine: app(StateMachinePort::class), tenant: app(TenantContext::class));

    JournalFixture::run(fixture: $f, operation: function () use ($f, $submissionId): void {
        app(SubmissionWriter::class)->submit(submissionId: $submissionId, studentId: $f['student']->id, contentText: 'Поздний ответ');
        $submission = Submission::query()->findOrFail($submissionId);
        expect($submission->status->value)->toBe('submitted')->and($submission->submitted_at->isAfter(now()->subMinutes(2)))->toBeTrue();
    });
});

it('returns a late non-submission atomically with the school-allowed zero mark', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f, attributes: ['due_at' => now()->subMinute()]);
    $submissionId = JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): string {
        $f['scale']->update(['config' => ['values' => ['0', '1', '2', '3', '4', '5']]]);

        return Submission::query()->where('assignment_id', $assignmentId)->firstOrFail()->id;
    });
    (new MarkOverdueSubmissionsJob(schoolId: $f['school']->id, submissionIds: [$submissionId]))->handle(machine: app(StateMachinePort::class), tenant: app(TenantContext::class));

    JournalFixture::run(fixture: $f, operation: function () use ($f, $submissionId): void {
        app(ReviewAndReturnAction::class)->return(submissionId: $submissionId, actorId: $f['teacher']->id, value: '0');
        $submission = Submission::query()->findOrFail($submissionId);
        expect($submission->status->value)->toBe('returned')->and(Mark::query()->findOrFail($submission->mark_id)->value)->toBe('0');
    });
});

it('rejects an AI-confirmed mark until AiCore can attest a confirmed task', function (): void {
    $f = JournalFixture::make();
    JournalFixture::run(fixture: $f, operation: function () use ($f): void {
        expect(fn () => Mark::factory()->create([
            'school_id' => $f['school']->id,
            'student_id' => $f['student']->id,
            'class_subject_id' => $f['subject']->id,
            'scale_id' => $f['scale']->id,
            'source' => 'ai_confirmed',
            'ai_task_id' => fake()->uuid(),
        ]))->toThrow(LogicException::class);
    });
});

it('does not expose a submission from another school', function (): void {
    $a = JournalFixture::make();
    $b = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $a);
    $submissionId = JournalFixture::run(fixture: $a, operation: fn (): string => Submission::query()->where('assignment_id', $assignmentId)->firstOrFail()->id);

    JournalFixture::run(fixture: $b, operation: function () use ($submissionId): void {
        expect(Submission::query()->find($submissionId))->toBeNull();
    });
});

it('creates a second independent attempt only after the first is returned', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id);
        app(ReviewAndReturnAction::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '3');
        $retakeId = app(SubmissionWriter::class)->createRetake(submissionId: $submission->id, actorId: $f['teacher']->id);

        expect(Submission::query()->findOrFail($retakeId)->attempt)->toBe(2)
            ->and(Submission::query()->findOrFail($retakeId)->status->value)->toBe('assigned');
    });
});
