<?php

declare(strict_types=1);

use AiCore\Application\Run\RejectAgentRun;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Journal\Application\Homework\CancelAiCheckForSubmission;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Homework\HomeworkAiCheckObserver;
use Journal\Application\Homework\RejectAiCheck;
use Journal\Application\Homework\RequestAiCheck;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Contracts\AssignmentInput;
use Journal\Contracts\AssignmentWriter;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkData;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Enums\MarkSource;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use SchoolOrg\Database\Seeders\SchoolOrgScopeLevelsSeeder;
use SchoolOrg\Domain\Models\AcademicTerm;
use Journal\Tests\Feature\Marks\JournalFixture;

require_once __DIR__.'/../Lifecycle/support.php';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
    $this->seed([SetScopeLevelsSeeder::class, SchoolOrgScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
    seedAiTaskLifecycle();
    app(HomeworkAiCheckObserver::class)->reset();
});

afterEach(function (): void {
    app(HomeworkAiCheckObserver::class)->reset();
    app(TenantContext::class)->clear();
});

function homeworkCheckFixture(array $attributes = []): array
{
    return JournalFixture::make(conduct: true);
}

function homeworkCheckIssue(array $fixture, array $attributes = []): string
{
    return JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $attributes): string {
        $assignment = app(AssignmentWriter::class)->issue(input: new AssignmentInput(
            classSubjectId: $fixture['subject']->id,
            source: 'teacher',
            description: 'Решить задачи 1–3.',
            classId: $fixture['class']->id,
            studyGroupId: $attributes['study_group_id'] ?? null,
            studentId: $attributes['student_id'] ?? null,
            disciplineId: $attributes['discipline_id'] ?? null,
            dueAt: $attributes['due_at'] ?? null,
        ), actorId: $fixture['teacher']->id);

        return $assignment->id;
    });
}

function homeworkCheckSubmit(array $fixture, string $assignmentId, string $mode): Submission
{
    return JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $assignmentId, $mode): Submission {
        app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $fixture['subject']->id, value: $mode);
        $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
        app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $fixture['student']->id, contentText: 'Ответ ученика');

        return Submission::query()->findOrFail($submission->id);
    });
}

describe('HomeworkCheck end-to-end', function (): void {
    it('creates one ai_confirmed mark and returns the submission after teacher confirmation', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission): void {
            expect($submission->status->value)->toBe('ai_checked')
                ->and($submission->ai_task_id)->not->toBeNull()
                ->and($submission->ai_suggested_value)->toBe('5');

            app(ConfirmAiCheck::class)->confirm(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                value: '4',
                feedback: 'Почти верно.',
            );

            $returned = Submission::query()->findOrFail($submission->id);
            $task = AiTask::query()->findOrFail($submission->ai_task_id);
            $marks = Mark::query()->where('submission_id', $submission->id)->get();

            expect($returned->status->value)->toBe('returned')
                ->and($task->status)->toBe(AiTaskStatus::Completed)
                ->and($marks)->toHaveCount(1)
                ->and($marks->first()->source->value)->toBe('ai_confirmed')
                ->and($marks->first()->ai_task_id)->toBe($submission->ai_task_id)
                ->and($marks->first()->value)->toBe('4');
        });
    });

    it('rolls back task confirmation when ai_confirmed mark insert fails', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission): void {
            app()->instance(MarkWriter::class, new class(app(MarkWriter::class)) implements MarkWriter
            {
                public function __construct(private MarkWriter $inner) {}

                public function record(MarkInput $input, string $actorId): MarkData
                {
                    return $this->inner->record(input: $input, actorId: $actorId);
                }

                public function correct(string $markId, string $value, string $actorId, ?string $comment = null): MarkData
                {
                    return $this->inner->correct(markId: $markId, value: $value, actorId: $actorId, comment: $comment);
                }

                public function effective(array $rootIds): array
                {
                    return $this->inner->effective($rootIds);
                }

                public function recordAiConfirmed(MarkInput $input, string $actorId, string $aiTaskId): MarkData
                {
                    throw new JournalException('Имитация сбоя INSERT ai_confirmed.');
                }
            });

            expect(fn () => app(ConfirmAiCheck::class)->confirm(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                value: '5',
            ))->toThrow(JournalException::class);

            $task = AiTask::query()->findOrFail($submission->ai_task_id);
            expect($task->status)->toBe(AiTaskStatus::AwaitingConfirmation)
                ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse()
                ->and(Submission::query()->findOrFail($submission->id)->status->value)->toBe('ai_checked');
        });
    });

    it('keeps ai_tasks.output unchanged when teacher overrides the mark value', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission): void {
            $outputBefore = app(AgentTaskReader::class)->output(taskId: $submission->ai_task_id);
            app(ConfirmAiCheck::class)->confirm(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                value: '3',
            );
            $outputAfter = app(AgentTaskReader::class)->output(taskId: $submission->ai_task_id);

            expect($outputAfter)->toBe($outputBefore)
                ->and(Mark::query()->where('submission_id', $submission->id)->value('value'))->toBe('3')
                ->and($submission->ai_suggested_value)->toBe('5');
        });
    });

    it('rejects AI without creating a mark and allows a subsequent manual grade', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission): void {
            $taskId = $submission->ai_task_id;
            app(RejectAiCheck::class)->reject(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                reason: 'Нужна ручная проверка.',
            );

            $task = AiTask::query()->findOrFail($taskId);
            $updated = Submission::query()->findOrFail($submission->id);

            expect($task->status)->toBe(AiTaskStatus::Rejected)
                ->and($task->rejected_reason)->toBe('Нужна ручная проверка.')
                ->and($updated->status->value)->toBe('teacher_reviewed')
                ->and($updated->ai_task_id)->toBeNull()
                ->and($updated->ai_feedback)->not->toBeNull()
                ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse();

            app(ReviewAndReturn::class)->return(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                value: '2',
            );

            expect(Mark::query()->where('submission_id', $submission->id)->firstOrFail()->source)->toBe(MarkSource::Manual);
        });
    });

    it('respects homework_check_mode degradation without losing submissions', function (string $mode, string $expectedStatus, bool $teacherRequest): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: $mode);

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission, $expectedStatus, $teacherRequest): void {
            expect($submission->status->value)->toBe($expectedStatus);

            if ($teacherRequest) {
                app(RequestAiCheck::class)->request(submissionId: $submission->id, actorId: $fixture['teacher']->id);
                expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe('ai_checked');
            }
        });
    })->with([
        'off' => ['off', 'submitted', false],
        'on_teacher_request' => ['on_teacher_request', 'submitted', true],
        'auto_on_submit' => ['auto_on_submit', 'ai_checked', false],
    ]);

    it('returns the same active task on duplicate AI check requests', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $assignmentId): void {
            app(SettingsPort::class)->put(key: 'ai.homework_check_mode', level: 'class_subject', scopeId: $fixture['subject']->id, value: 'on_teacher_request');
            $submission = Submission::query()->where('assignment_id', $assignmentId)->firstOrFail();
            app(SubmissionWriter::class)->submit(submissionId: $submission->id, studentId: $fixture['student']->id, contentText: 'Ответ');

            app(RequestAiCheck::class)->request(submissionId: $submission->id, actorId: $fixture['teacher']->id);
            $firstTaskId = Submission::query()->findOrFail($submission->id)->ai_task_id;
            app(RequestAiCheck::class)->request(submissionId: $submission->id, actorId: $fixture['teacher']->id);

            expect(Submission::query()->findOrFail($submission->id)->ai_task_id)->toBe($firstTaskId)
                ->and(AiTask::query()->count())->toBe(1);
        });
    });

    it('refuses ai_confirmed marks when the ai task is not attested', function (): void {
        $fixture = homeworkCheckFixture();

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture): void {
            expect(fn () => app(MarkWriter::class)->recordAiConfirmed(
                input: JournalFixture::input(fixture: $fixture, value: '5'),
                actorId: $fixture['teacher']->id,
                aiTaskId: (string) str()->uuid7(),
            ))->toThrow(JournalException::class);
        });
    });

    it('cancels an active AI run for a submission', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($submission): void {
            $taskId = $submission->ai_task_id;
            app(CancelAiCheckForSubmission::class)->execute(submissionId: $submission->id);

            expect(AiTask::query()->findOrFail($taskId)->status)->toBe(AiTaskStatus::Cancelled)
                ->and(Submission::query()->findOrFail($submission->id)->ai_task_id)->toBeNull();
        });
    });

    it('rolls back task reject and submission review when a later reject step fails', function (string $step): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission, $step): void {
            app(HomeworkAiCheckObserver::class)->failAt(
                step: $step,
                error: new RuntimeException("fault:{$step}"),
            );

            expect(fn () => app(RejectAiCheck::class)->reject(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                reason: 'Нужна ручная проверка.',
            ))->toThrow(RuntimeException::class, "fault:{$step}");

            $task = AiTask::query()->findOrFail($submission->ai_task_id);
            $fresh = Submission::query()->findOrFail($submission->id);

            expect($task->status)->toBe(AiTaskStatus::AwaitingConfirmation)
                ->and($fresh->status->value)->toBe('ai_checked')
                ->and($fresh->ai_task_id)->toBe($submission->ai_task_id);

            app(HomeworkAiCheckObserver::class)->reset();
            app(RejectAiCheck::class)->reject(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                reason: 'Нужна ручная проверка.',
            );

            expect(AiTask::query()->findOrFail($submission->ai_task_id)->status)->toBe(AiTaskStatus::Rejected)
                ->and(Submission::query()->findOrFail($submission->id)->status->value)->toBe('teacher_reviewed')
                ->and(Submission::query()->findOrFail($submission->id)->ai_task_id)->toBeNull();
        });
    })->with(['task', 'review', 'cleared']);

    it('recovers a rejected task left on an ai_checked submission', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission): void {
            app(RejectAgentRun::class)->execute(
                taskId: $submission->ai_task_id,
                actorId: $fixture['teacher']->id,
                reason: 'Частичный отказ.',
            );

            expect(AiTask::query()->findOrFail($submission->ai_task_id)->status)->toBe(AiTaskStatus::Rejected)
                ->and(Submission::query()->findOrFail($submission->id)->status->value)->toBe('ai_checked');

            app(RejectAiCheck::class)->reject(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                reason: 'Довести отклонение.',
            );

            $fresh = Submission::query()->findOrFail($submission->id);
            expect($fresh->status->value)->toBe('teacher_reviewed')
                ->and($fresh->ai_task_id)->toBeNull()
                ->and(AiTask::query()->findOrFail($submission->ai_task_id)->rejected_reason)->toBe('Частичный отказ.')
                ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse();
        });
    });

    it('is safe to reject an already rejected AI check twice', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $submission): void {
            $action = app(RejectAiCheck::class);
            $action->reject(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                reason: 'Нужна ручная проверка.',
            );
            $action->reject(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                reason: 'Повтор.',
            );

            expect(Submission::query()->findOrFail($submission->id)->status->value)->toBe('teacher_reviewed')
                ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse();
        });
    });

    it('does not confirm after reject or reject after confirm', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $rejected = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $rejected): void {
            app(RejectAiCheck::class)->reject(
                submissionId: $rejected->id,
                actorId: $fixture['teacher']->id,
                reason: 'Отказ.',
            );

            expect(fn () => app(ConfirmAiCheck::class)->confirm(
                submissionId: $rejected->id,
                actorId: $fixture['teacher']->id,
                value: '5',
            ))->toThrow(JournalException::class);
        });

        $confirmedAssignment = homeworkCheckIssue(fixture: $fixture);
        $confirmed = homeworkCheckSubmit(fixture: $fixture, assignmentId: $confirmedAssignment, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $confirmed): void {
            app(ConfirmAiCheck::class)->confirm(
                submissionId: $confirmed->id,
                actorId: $fixture['teacher']->id,
                value: '5',
            );

            expect(fn () => app(RejectAiCheck::class)->reject(
                submissionId: $confirmed->id,
                actorId: $fixture['teacher']->id,
                reason: 'Поздно.',
            ))->toThrow(JournalException::class)
                ->and(Submission::query()->findOrFail($confirmed->id)->status->value)->toBe('returned')
                ->and(Mark::query()->where('submission_id', $confirmed->id)->count())->toBe(1);
        });
    });

    it('rejects AI confirmation when assignment and submission terms diverge', function (): void {
        $fixture = homeworkCheckFixture();
        $assignmentId = homeworkCheckIssue(fixture: $fixture);
        $submission = homeworkCheckSubmit(fixture: $fixture, assignmentId: $assignmentId, mode: 'auto_on_submit');

        JournalFixture::run(fixture: $fixture, operation: function () use ($fixture, $assignmentId, $submission): void {
            $otherTerm = AcademicTerm::factory()->create([
                'school_id' => $fixture['school']->id,
                'academic_year_id' => $fixture['year']->id,
                'number' => 2,
                'name' => 'Second quarter',
                'starts_on' => '2026-11-01',
                'ends_on' => '2026-12-31',
            ]);
            Assignment::query()->whereKey($assignmentId)->update(['term_id' => $fixture['term']->id]);
            Submission::query()->whereKey($submission->id)->update(['term_id' => $otherTerm->id]);

            expect(fn () => app(ConfirmAiCheck::class)->confirm(
                submissionId: $submission->id,
                actorId: $fixture['teacher']->id,
                value: '5',
            ))->toThrow(JournalException::class, 'Сдача и задание должны хранить один учебный период.');

            expect(AiTask::query()->findOrFail($submission->ai_task_id)->status)->toBe(AiTaskStatus::AwaitingConfirmation)
                ->and(Mark::query()->where('submission_id', $submission->id)->exists())->toBeFalse()
                ->and(Submission::query()->findOrFail($submission->id)->status->value)->toBe('ai_checked');
        });
    });
});
