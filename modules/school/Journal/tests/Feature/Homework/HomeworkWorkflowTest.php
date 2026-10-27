<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Journal\Application\Homework\RequestAiCheck;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Application\Jobs\MarkOverdueSubmissionsJob;
use Journal\Application\Ports\Files\AttachFile;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkData;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\ScriptedFiles;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Tests\Support\AuditRecord as AuditLog;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;
use SchoolOrg\Tests\Support\SchoolPolicy;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    SchoolPolicy::forEverySchool();
});

function issueHomework(array $fixture, array $attributes = []): string
{
    return JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $attributes): string {
        $assignment = app(AssignmentWriter::class)->issue(input: new AssignmentInput(
            classSubjectId: $attributes['class_subject_id'] ?? $fixture['subject']->id,
            source: $attributes['source'] ?? 'teacher',
            description: $attributes['description'] ?? 'Решить задачи 1–3.',
            classId: $attributes['class_id'] ?? $fixture['class']->id,
            studyGroupId: $attributes['study_group_id'] ?? null,
            studentId: $attributes['student_id'] ?? null,
            disciplineId: $attributes['discipline_id'] ?? null,
            dueAt: $attributes['due_at'] ?? null,
        ), actorId: $fixture['teacher']->id);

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
        $assignment = app(AssignmentWriter::class)->issue(input: new AssignmentInput(
            classSubjectId: $subject->id,
            source: 'teacher',
            description: 'Для учебной группы.',
            studyGroupId: $group->id,
        ), actorId: $f['teacher']->id);

        expect(Submission::query()->where('assignment_id', $assignment->id)->where('status', 'assigned')->count())->toBe(2);
    });
});

// The ai owner serves no agent run yet (school.ai.agent_runner.run is CapabilityUnavailable until its protocol exists), so
// every mode degrades explicitly: the submission is kept as submitted and the unavailable check is audited. The
// ai_checked path with a running agent moves with the ai owner.
it('uses the explicit degradation behaviour for all AI modes without losing a submission', function (string $mode, bool $requestAiAfterSubmit, int $unavailableAudits): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId, $mode, $requestAiAfterSubmit, $unavailableAudits): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: $mode);
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id, contentText: 'Ответ');

        expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe('submitted');
        if ($requestAiAfterSubmit) {
            expect(fn () => app(RequestAiCheck::class)->request(submissionId: $submission->id, actorId: $f['teacher']->id))
                ->toThrow(CapabilityUnavailable::class, 'school.ai.agent_runner.run');
            expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe('submitted');
        }
        expect(AuditLog::query()->where('action', 'journal.homework.ai_unavailable')->where('object_id', $submission->id)->count())->toBe($unavailableAudits);
        expect($submission->fresh()->ai_check_intent['state'] ?? null)->toBe($mode === 'off' ? null : 'unknown');
    });
})->with([
    'off' => ['off', false, 0],
    'teacher-request' => ['on_teacher_request', true, 1],
    'auto' => ['auto_on_submit', false, 1],
]);

it('returns a reviewed submission with its manual mark in one transaction and writes both events to outbox', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        $file = ScriptedFiles::current()->upload($f['school']->id);
        app(AttachFile::class)->attach(fileId: $file, attachableType: Submission::class, attachableId: $submission->id);
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id);
        app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '5', feedback: 'Верно.');

        $returned = Submission::query()->findOrFail($submission->id);
        $mark = Mark::query()->findOrFail($returned->mark_id);
        expect($returned->status->value)->toBe('returned')
            ->and($mark->mark_kind->value)->toBe('homework')
            ->and($mark->assignment_id)->toBe($assignmentId)
            ->and($mark->submission_id)->toBe($submission->id)
            ->and(ScriptedFiles::current()->hold($file))->toBe('academic_archive')
            ->and(ScriptedFiles::current()->isArchived(Submission::class, $submission->id))->toBeTrue()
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
        app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '5');

        $lateFile = ScriptedFiles::current()->upload($f['school']->id);
        app(AttachFile::class)->attach(fileId: $lateFile, attachableType: Submission::class, attachableId: $submission->id);

        expect(ScriptedFiles::current()->hold($lateFile))->toBe('academic_archive')
            ->and(ScriptedFiles::current()->isArchived(Submission::class, $submission->id))->toBeTrue();
    });
});

it('rolls back the return transition when mark recording fails', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        $file = ScriptedFiles::current()->upload($f['school']->id);
        app(AttachFile::class)->attach(fileId: $file, attachableType: Submission::class, attachableId: $submission->id);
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

            public function recordAiConfirmed(MarkInput $input, string $actorId, string $aiTaskId): MarkData
            {
                throw new JournalException('Не используется.');
            }
        });
        expect(fn () => app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '5'))->toThrow(JournalException::class);

        expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe('submitted')
            ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse()
            ->and(ScriptedFiles::current()->hold($file))->toBeNull();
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
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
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
        app(ReviewAndReturn::class)->return(submissionId: $submissionId, actorId: $f['teacher']->id, value: '0');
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
        app(ReviewAndReturn::class)->return(submissionId: $submission->id, actorId: $f['teacher']->id, value: '3');
        $retakeId = app(SubmissionWriter::class)->createRetake(submissionId: $submission->id, actorId: $f['teacher']->id);

        expect(Submission::query()->findOrFail($retakeId)->attempt)->toBe(2)
            ->and(Submission::query()->findOrFail($retakeId)->status->value)->toBe('assigned');
    });
});

it('rejects a manual return when assignment and submission terms diverge', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id, contentText: 'Ответ');
        $otherTerm = AcademicTerm::factory()->create([
            'school_id' => $f['school']->id,
            'academic_year_id' => $f['year']->id,
            'number' => 2,
            'name' => 'Second quarter',
            'starts_on' => '2026-11-01',
            'ends_on' => '2026-12-31',
        ]);
        Assignment::query()->whereKey($assignmentId)->update(['term_id' => $f['term']->id]);
        Submission::query()->whereKey($submission->id)->update(['term_id' => $otherTerm->id]);

        expect(fn () => app(ReviewAndReturn::class)->return(
            submissionId: $submission->id,
            actorId: $f['teacher']->id,
            value: '4',
        ))->toThrow(JournalException::class, 'Сдача и задание должны хранить один учебный период.');

        expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe('submitted')
            ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse();
    });
});

it('resolves a missing homework term once and writes it onto the returned mark', function (): void {
    $f = JournalFixture::make();
    $assignmentId = issueHomework(fixture: $f);
    JournalFixture::run(fixture: $f, operation: function () use ($f, $assignmentId): void {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $f['subject']->id, value: 'off');
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $f['student']->id, contentText: 'Ответ');
        Assignment::query()->whereKey($assignmentId)->update(['term_id' => null]);
        Submission::query()->whereKey($submission->id)->update(['term_id' => null]);

        app(ReviewAndReturn::class)->return(
            submissionId: $submission->id,
            actorId: $f['teacher']->id,
            value: '5',
        );

        $returned = Submission::query()->findOrFail($submission->id);
        $assignment = Assignment::query()->findOrFail($assignmentId);
        $mark = Mark::query()->findOrFail($returned->mark_id);

        expect($assignment->term_id)->toBe($f['term']->id)
            ->and($returned->term_id)->toBe($f['term']->id)
            ->and($mark->term_id)->toBe($f['term']->id)
            ->and($returned->status->value)->toBe('returned');
    });
});
