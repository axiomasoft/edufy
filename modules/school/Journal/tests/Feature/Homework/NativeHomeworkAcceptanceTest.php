<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Homework;

use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Homework\HomeworkAiCheckObserver;
use Journal\Application\Homework\RejectAiCheck;
use Journal\Application\Homework\RequestAiCheck;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Application\Ports\Ai\AgentRunHandle;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;
use Journal\Application\Ports\Platform\SettingsPort;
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
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\HomeworkOwnerFacts;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Tests\Support\AuditRecord;
use SchoolOrg\Tests\Support\CanonicalAccount;
use SchoolOrg\Tests\Support\OutboxEvent;

/** Journal predicates only: answered AI facts cannot prove remote delivery or a shared rollback. */
final class NativeHomeworkAcceptanceTest extends ServiceTestCase
{
    use CommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00 UTC'));
        app(HomeworkAiCheckObserver::class)->reset();
    }

    protected function tearDown(): void
    {
        app(HomeworkAiCheckObserver::class)->reset();
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    #[DataProvider('overrideValues')]
    public function test_confirmation_returns_one_mark_with_the_teacher_override_and_retains_the_proposal(string $value): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f, $value): void {
            [$submission, $facts] = $this->proposal($f);
            $outputBefore = $facts->output($submission->ai_task_id);
            app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, $value, 'Почти верно.');

            $returned = $submission->fresh();
            $marks = Mark::query()->where('submission_id', $submission->id)->get();
            self::assertSame('returned', $returned->status->value);
            self::assertCount(1, $marks);
            $mark = $marks->sole();
            self::assertSame(MarkSource::AiConfirmed, $mark->source);
            self::assertSame($submission->ai_task_id, $mark->ai_task_id);
            self::assertSame($submission->assignment_id, $mark->assignment_id);
            self::assertSame($submission->id, $mark->submission_id);
            self::assertSame($mark->id, $returned->mark_id);
            self::assertSame($value, $mark->value);
            self::assertSame('Почти верно.', $returned->teacher_feedback);
            self::assertSame('5', $returned->ai_suggested_value);
            self::assertSame($submission->ai_feedback, $returned->ai_feedback);
            self::assertSame($outputBefore, $facts->output($submission->ai_task_id));
            self::assertSame('completed', $facts->state);
            self::assertSame([['command' => 'confirm', 'taskId' => $submission->ai_task_id, 'actorId' => $f['teacher']->id, 'reason' => null]], $facts->calls);
        });
    }

    public static function overrideValues(): array
    {
        return ['confirmation' => ['4'], 'output retained' => ['3']];
    }

    #[DataProvider('checkModes')]
    public function test_modes_and_repeated_requests_keep_the_submission_and_mirror_only_named_owner_answers(string $mode): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f, $mode): void {
            $assignment = app(AssignmentWriter::class)->issue(new AssignmentInput(
                classSubjectId: $f['subject']->id, source: 'teacher', description: 'Решить задачи 1–3.', classId: $f['class']->id,
            ), $f['teacher']->id);
            $submission = Submission::query()->where('assignment_id', $assignment->id)->sole();
            app(SettingsPort::class)->put('ai.homework_check_mode', 'class_subject', $f['subject']->id, $mode);
            $taskId = (string) Str::uuid7();
            $preview = ['ai_suggested_value' => '5', 'ai_feedback' => [['feedback' => 'Original proposal']], 'ai_confidence' => 0.9];
            (new HomeworkOwnerFacts($taskId, ['preview' => $preview]))->bind();
            $runner = \Mockery::mock(AgentRunner::class);
            if ($mode === 'off') {
                $runner->shouldNotReceive('run');
            } else {
                $runner->shouldReceive('run')->once()
                    ->withArgs(function (AgentRunRequest $request) use ($f, $mode, $submission): bool {
                        self::assertSame('homework_check', $request->agentCode);
                        self::assertSame($f['school']->id, $request->schoolId);
                        self::assertSame('jrn_submissions', $request->subjectType);
                        self::assertSame($submission->id, $request->subjectId);
                        self::assertSame($f['student']->id, $request->studentId);
                        self::assertSame($f[$mode === 'auto_on_submit' ? 'student' : 'teacher']->id, $request->initiatedBy);
                        self::assertEquals(['assignment_description' => 'Решить задачи 1–3.', 'content_text' => 'Ответ ученика', 'answers' => null], $request->input);

                        return true;
                    })
                    // Explicit owner answers; this double implements no AI admission or deduplication policy.
                    ->andReturn(new AgentRunHandle($taskId, 'awaiting_confirmation'), new AgentRunHandle($taskId, 'awaiting_confirmation', reused: true));
            }
            app()->instance(AgentRunner::class, $runner);
            app(SubmissionWriter::class)->submit($submission->id, $f['student']->id, 'Ответ ученика');
            self::assertSame($mode === 'auto_on_submit' ? 'ai_checked' : 'submitted', $submission->fresh()->status->value);
            if ($mode === 'on_teacher_request') {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::assertSame('ai_checked', $submission->fresh()->status->value);
                self::assertSame($taskId, $submission->fresh()->ai_task_id);
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
            }
            $fresh = $submission->fresh();
            self::assertSame('Ответ ученика', $fresh->content_text);
            self::assertSame($assignment->id, $fresh->assignment_id);
            self::assertSame($f['student']->id, $fresh->student_id);
            self::assertSame($mode === 'off' ? null : $taskId, $fresh->ai_task_id);
            self::assertSame($mode === 'off' ? null : '5', $fresh->ai_suggested_value);
            self::assertSame($mode === 'off' ? null : $preview['ai_feedback'], $fresh->ai_feedback);
            self::assertSame(0, Mark::query()->count());
        });
    }

    public static function checkModes(): array
    {
        return ['off' => ['off'], 'on_teacher_request' => ['on_teacher_request'], 'auto_on_submit' => ['auto_on_submit']];
    }

    public function test_mark_insert_failure_rolls_back_journal_but_cannot_undo_an_answered_ai_confirmation(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->proposal($f);
            $before = $submission->getAttributes();
            $events = OutboxEvent::query()->count();
            $audits = AuditRecord::query()->count();
            $writer = app(MarkWriter::class);
            app()->instance(MarkWriter::class, new class($writer) implements MarkWriter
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
            try {
                app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '5');
                self::fail('Failed mark insertion returned a submission.');
            } catch (JournalException $error) {
                self::assertSame('Имитация сбоя INSERT ai_confirmed.', $error->getMessage());
            }
            self::assertSame($before, $submission->fresh()->getAttributes());
            self::assertSame(0, Mark::query()->count());
            self::assertSame($events, OutboxEvent::query()->count());
            self::assertSame($audits, AuditRecord::query()->count());
            self::assertSame('completed', $facts->state);
            self::assertCount(1, $facts->calls);
            app()->instance(MarkWriter::class, $writer);
            $replacement = CanonicalAccount::factory()->create()->id;
            SchoolStaff::factory()->create(['school_id' => $f['school']->id, 'user_id' => $replacement, 'position' => 'admin']);
            foreach ([[$f['teacher']->id, '4'], [$replacement, '5']] as [$actor, $value]) {
                try {
                    app(ConfirmAiCheck::class)->confirm($submission->id, $actor, $value);
                    self::fail('A different decision applied the previous AI confirmation.');
                } catch (JournalException $error) {
                    self::assertSame('AI has no confirmation receipt for this operation.', $error->getMessage());
                    self::assertSame(0, Mark::query()->count());
                }
            }
            app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '5');
            self::assertSame('returned', $submission->fresh()->status->value);
            self::assertSame($submission->fresh()->mark_id, Mark::query()->sole()->id);
            self::assertCount(1, $facts->calls);
        });
    }

    public function test_rejection_preserves_feedback_allows_manual_grading_and_repeats_without_another_command(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->proposal($f);
            $action = app(RejectAiCheck::class);
            $action->reject($submission->id, $f['teacher']->id, 'Нужна ручная проверка.');
            $events = OutboxEvent::query()->count();
            $audits = AuditRecord::query()->count();
            $action->reject($submission->id, $f['teacher']->id, 'Повтор.');
            self::assertSame('teacher_reviewed', $submission->fresh()->status->value);
            self::assertNull($submission->fresh()->ai_task_id);
            self::assertSame($submission->ai_feedback, $submission->fresh()->ai_feedback);
            self::assertSame(0, Mark::query()->count());
            self::assertSame($events, OutboxEvent::query()->count());
            self::assertSame($audits, AuditRecord::query()->count());
            self::assertSame([['command' => 'reject', 'taskId' => $submission->ai_task_id, 'actorId' => $f['teacher']->id, 'reason' => 'Нужна ручная проверка.']], $facts->calls);
            app(ReviewAndReturn::class)->return($submission->id, $f['teacher']->id, '2');
            self::assertSame('returned', $submission->fresh()->status->value);
            $mark = Mark::query()->where('submission_id', $submission->id)->sole();
            self::assertSame(MarkSource::Manual, $mark->source);
            self::assertSame('2', $mark->value);
            self::assertSame($mark->id, $submission->fresh()->mark_id);
        });
    }

    #[DataProvider('rejectSteps')]
    public function test_rejection_fault_rolls_back_local_steps_and_retry_finishes_an_answered_rejection(string $step): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f, $step): void {
            [$submission, $facts] = $this->proposal($f);
            $before = $submission->getAttributes();
            $events = OutboxEvent::query()->count();
            $audits = AuditRecord::query()->count();
            app(HomeworkAiCheckObserver::class)->failAt($step, new \RuntimeException("fault:{$step}"));
            try {
                app(RejectAiCheck::class)->reject($submission->id, $f['teacher']->id, 'Частичный отказ.');
                self::fail('Faulted rejection committed local review.');
            } catch (\RuntimeException $error) {
                self::assertSame("fault:{$step}", $error->getMessage());
            }
            self::assertSame($before, $submission->fresh()->getAttributes());
            self::assertSame(0, Mark::query()->count());
            self::assertSame($events, OutboxEvent::query()->count());
            self::assertSame($audits, AuditRecord::query()->count());
            self::assertSame('rejected', $facts->state); // No remote rollback is claimed.
            self::assertCount(1, $facts->calls);

            app(HomeworkAiCheckObserver::class)->reset();
            app(RejectAiCheck::class)->reject($submission->id, $f['teacher']->id, 'Довести отклонение.');
            self::assertSame('teacher_reviewed', $submission->fresh()->status->value);
            self::assertNull($submission->fresh()->ai_task_id);
            self::assertSame($submission->ai_feedback, $submission->fresh()->ai_feedback);
            self::assertSame(0, Mark::query()->count());
            self::assertCount(1, $facts->calls);
            self::assertSame('Частичный отказ.', $facts->calls[0]['reason']);
        });
    }

    public static function rejectSteps(): array
    {
        return ['task' => ['task'], 'review' => ['review'], 'cleared' => ['cleared']];
    }

    public function test_confirm_and_reject_cannot_reverse_each_others_terminal_owner_outcome(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$rejected, $rejectedFacts] = $this->proposal($f);
            app(RejectAiCheck::class)->reject($rejected->id, $f['teacher']->id, 'Отказ.');
            try {
                app(ConfirmAiCheck::class)->confirm($rejected->id, $f['teacher']->id, '5');
                self::fail('Confirmed a rejected owner link.');
            } catch (JournalException) {
                self::assertSame('teacher_reviewed', $rejected->fresh()->status->value);
                self::assertSame(0, Mark::query()->count());
                self::assertCount(1, $rejectedFacts->calls);
            }

            [$confirmed, $confirmedFacts] = $this->proposal($f);
            app(ConfirmAiCheck::class)->confirm($confirmed->id, $f['teacher']->id, '5');
            foreach (['reject', 'confirm'] as $operation) {
                try {
                    if ($operation === 'reject') {
                        app(RejectAiCheck::class)->reject($confirmed->id, $f['teacher']->id, 'Поздно.');
                    } else {
                        app(ConfirmAiCheck::class)->confirm($confirmed->id, $f['teacher']->id, '4');
                    }
                    self::fail('Repeated terminal grading was accepted.');
                } catch (JournalException) {
                    self::assertSame('returned', $confirmed->fresh()->status->value);
                    self::assertSame(1, Mark::query()->where('submission_id', $confirmed->id)->count());
                    self::assertCount(1, $confirmedFacts->calls);
                }
            }
        });
    }

    public function test_divergent_terms_preserve_journal_but_do_not_roll_back_the_answered_ai_fact(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->proposal($f);
            $other = AcademicTerm::factory()->create([
                'school_id' => $f['school']->id, 'academic_year_id' => $f['year']->id,
                'number' => 2, 'name' => 'Second quarter', 'starts_on' => '2026-11-01', 'ends_on' => '2026-12-31',
            ]);
            $submission->update(['term_id' => $other->id]);
            $before = $submission->fresh()->getAttributes();
            try {
                app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '5');
                self::fail('Graded a divergent term.');
            } catch (JournalException $error) {
                self::assertSame('Сдача и задание должны хранить один учебный период.', $error->getMessage());
            }
            self::assertSame($before, $submission->fresh()->getAttributes());
            self::assertSame(0, Mark::query()->count());
            self::assertSame('completed', $facts->state);
            self::assertCount(1, $facts->calls);
        });
    }

    public function test_current_teacher_authority_is_checked_before_commands_and_before_idempotent_rejection(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->proposal($f);
            [$rejected, $rejectedFacts] = $this->proposal($f);
            app(RejectAiCheck::class)->reject($rejected->id, $f['teacher']->id, 'Первый отказ.');
            $rejectedCalls = $rejectedFacts->calls;
            $f['subject']->update(['teacher_id' => CanonicalAccount::factory()->create()->id]);
            foreach (['confirm', 'reject', 'repeat_reject'] as $operation) {
                $target = $operation === 'repeat_reject' ? $rejected : $submission;
                ($operation === 'repeat_reject' ? $rejectedFacts : $facts)->bind();
                $before = $target->fresh()->getAttributes();
                try {
                    if ($operation === 'confirm') {
                        app(ConfirmAiCheck::class)->confirm($target->id, $f['teacher']->id, '5');
                    } else {
                        app(RejectAiCheck::class)->reject($target->id, $f['teacher']->id, 'Отказ.');
                    }
                    self::fail('Former responsible teacher retained grading authority.');
                } catch (JournalException $error) {
                    self::assertSame('Запись разрешена учителю преподавания или администратору школы.', $error->getMessage());
                }
                self::assertSame($before, $target->fresh()->getAttributes());
                self::assertSame([], $facts->calls);
                self::assertSame($rejectedCalls, $rejectedFacts->calls);
                self::assertSame(0, Mark::query()->count());
            }
        });
    }

    private function proposal(array $f): array
    {
        $assignment = Assignment::factory()->create([
            'school_id' => $f['school']->id, 'class_subject_id' => $f['subject']->id,
            'class_session_id' => $f['session']->id, 'student_id' => $f['student']->id,
            'created_by' => $f['teacher']->id, 'term_id' => $f['term']->id,
        ]);
        $task = (string) Str::uuid7();
        $submission = Submission::factory()->create([
            'school_id' => $f['school']->id, 'assignment_id' => $assignment->id,
            'student_id' => $f['student']->id, 'term_id' => $f['term']->id, 'status' => 'ai_checked',
            'ai_task_id' => $task, 'ai_feedback' => ['feedback' => 'Original proposal'],
            'ai_suggested_value' => '5', 'submitted_at' => now(),
        ])->fresh();
        $facts = new HomeworkOwnerFacts($task);
        $facts->bind();

        return [$submission, $facts];
    }
}
