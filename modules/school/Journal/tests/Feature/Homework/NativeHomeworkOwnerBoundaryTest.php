<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Homework;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Journal\Application\Homework\CancelAiCheckForSubmission;
use Journal\Application\Homework\ConfirmAiCheck;
use Journal\Application\Homework\RejectAiCheck;
use Journal\Application\Ports\Ai\HomeworkIntegrityScan;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Contracts\JournalException;
use Journal\Domain\Events\HomeworkReturned;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\Submission;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\HomeworkOwnerFacts;
use SchoolOrg\Tests\Support\AuditRecord;
use SchoolOrg\Tests\Support\OutboxEvent;
use Symfony\Component\Process\Process;

final class NativeHomeworkOwnerBoundaryTest extends ServiceTestCase
{
    use CommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-09-14 10:00:00 UTC'));
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        OwnerRuntimeFixture::restore();
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_integrity_scan_preserves_clean_and_deliberately_broken_owner_pairs(): void
    {
        $f = JournalFixture::make();
        $foreign = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->submission($f);
            $scan = app(HomeworkIntegrityScan::class);
            self::assertSame([], $scan->returnedSubmissionIdsMissingMark());
            self::assertSame([], $scan->brokenAiConfirmedMarkIds());
            app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '5');
            self::assertSame([], $scan->returnedSubmissionIdsMissingMark());
            self::assertSame([], $scan->brokenAiConfirmedMarkIds());
            $mark = Mark::query()->findOrFail($submission->fresh()->mark_id);
            // Imported invalid history: returned without a mark, and its original AI mark no longer paired.
            Submission::query()->whereKey($submission->id)->update(['mark_id' => null]);
            self::assertSame([$submission->id], $scan->returnedSubmissionIdsMissingMark());
            self::assertSame([$mark->id], $scan->brokenAiConfirmedMarkIds());
            self::assertSame('completed', $facts->state);
        });
        JournalFixture::run($foreign, function (): void {
            self::assertSame([], app(HomeworkIntegrityScan::class)->returnedSubmissionIdsMissingMark());
            self::assertSame([], app(HomeworkIntegrityScan::class)->brokenAiConfirmedMarkIds());
        });
    }

    public function test_default_owner_ports_deny_confirm_reject_and_withdrawal_without_local_effects(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission] = $this->submission($f, bind: false);
            $events = OutboxEvent::query()->count();
            $audits = AuditRecord::query()->count();
            foreach ([
                ['school.ai.agent_task_reader.isAwaitingConfirmation', fn () => app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '5')],
                ['school.ai.agent_task_reader.status', fn () => app(RejectAiCheck::class)->reject($submission->id, $f['teacher']->id, 'decline')],
                ['school.ai.agent_task_reader.isCancellable', fn () => app(CancelAiCheckForSubmission::class)->execute($submission->id, $f['teacher']->id)],
                ['school.ai.task_confirmation.confirm', fn () => app(TaskConfirmation::class)->confirm($submission->ai_task_id, $f['teacher']->id)],
                ['school.ai.task_confirmation.reject', fn () => app(TaskConfirmation::class)->reject($submission->ai_task_id, $f['teacher']->id, 'decline')],
            ] as [$capability, $operation]) {
                try {
                    $operation();
                    self::fail('Unavailable owner boundary accepted a command.');
                } catch (CapabilityUnavailable $error) {
                    self::assertStringContainsString($capability, $error->getMessage());
                }
                self::assertSame('ai_checked', $submission->fresh()->status->value);
                self::assertNotNull($submission->fresh()->ai_task_id);
                self::assertNull($submission->fresh()->mark_id);
                self::assertSame(0, Mark::query()->count());
                self::assertSame($events, OutboxEvent::query()->count());
                self::assertSame($audits, AuditRecord::query()->count());
            }
        });
    }

    public function test_withdrawal_clears_only_the_owner_link_after_an_answer_and_is_idempotent(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->submission($f);
            $before = $submission->fresh()->getAttributes();
            app(CancelAiCheckForSubmission::class)->execute($submission->id, $f['teacher']->id);
            self::assertNull($submission->fresh()->ai_task_id);
            self::assertSame('ai_checked', $submission->fresh()->status->value);
            foreach (['mark_id', 'ai_feedback', 'student_id', 'assignment_id'] as $key) {
                self::assertSame($before[$key], $submission->fresh()->getAttributes()[$key]);
            }
            self::assertSame([['command' => 'cancel', 'taskId' => $before['ai_task_id'], 'actorId' => $f['teacher']->id, 'reason' => null]], $facts->calls);
            app(CancelAiCheckForSubmission::class)->execute($submission->id, $f['teacher']->id);
            self::assertCount(1, $facts->calls);
            self::assertSame(0, Mark::query()->count());
        });
    }

    public function test_failed_or_non_cancellable_answer_retains_the_link(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->submission($f);
            $facts->state = 'completed';
            try {
                app(CancelAiCheckForSubmission::class)->execute($submission->id, $f['teacher']->id);
                self::fail('Terminal answer allowed withdrawal.');
            } catch (JournalException) {
                self::assertSame($submission->ai_task_id, $submission->fresh()->ai_task_id);
                self::assertSame([], $facts->calls);
            }
            $facts->state = 'awaiting_confirmation';
            $facts->afterCommand = static fn () => throw new \RuntimeException('lost cancellation reply');
            try {
                app(CancelAiCheckForSubmission::class)->execute($submission->id, $f['teacher']->id);
                self::fail('Lost reply cleared the owner link.');
            } catch (\RuntimeException $error) {
                self::assertSame('lost cancellation reply', $error->getMessage());
                self::assertSame($submission->ai_task_id, $submission->fresh()->ai_task_id);
                self::assertSame('cancelled', $facts->state);
            }
        });
    }

    public function test_confirmation_rolls_back_only_journal_on_return_persistence_loss(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->submission($f);
            $events = OutboxEvent::query()->count();
            $audits = AuditRecord::query()->count();
            $bus = app(EventBus::class);
            app()->instance(EventBus::class, new class($bus) implements EventBus
            {
                public function __construct(private EventBus $bus) {}

                public function publish(DomainEvent $event): void
                {
                    if ($event instanceof HomeworkReturned) {
                        throw new \RuntimeException('return persistence loss');
                    }
                    $this->bus->publish($event);
                }
            });
            try {
                app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '5');
                self::fail('Failed return persistence committed a mark.');
            } catch (\RuntimeException $error) {
                self::assertSame('return persistence loss', $error->getMessage());
            }
            self::assertSame('completed', $facts->state); // The answered remote fact is not in Journal's transaction.
            self::assertCount(1, $facts->calls);
            self::assertSame('ai_checked', $submission->fresh()->status->value);
            self::assertSame($submission->ai_task_id, $submission->fresh()->ai_task_id);
            self::assertNull($submission->fresh()->mark_id);
            self::assertNull($submission->fresh()->reviewed_by);
            self::assertSame(0, Mark::query()->count());
            self::assertSame($events, OutboxEvent::query()->count());
            self::assertSame($audits, AuditRecord::query()->count());
        });
    }

    public function test_unauthorized_student_cannot_confirm_or_reject_even_with_positive_component_facts(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $facts] = $this->submission($f);
            foreach ([
                fn () => app(ConfirmAiCheck::class)->confirm($submission->id, $f['student']->id, '5'),
                fn () => app(RejectAiCheck::class)->reject($submission->id, $f['student']->id, 'decline'),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('Student graded homework.');
                } catch (JournalException) {
                    self::assertSame([], $facts->calls);
                    self::assertSame('ai_checked', $submission->fresh()->status->value);
                    self::assertSame(0, Mark::query()->count());
                }
            }
        });
    }

    public function test_confirm_winner_serializes_reject_on_the_journal_row(): void
    {
        $this->race('confirm');
    }

    public function test_reject_winner_serializes_confirm_on_the_journal_row(): void
    {
        $this->race('reject');
    }

    private function submission(array $f, bool $bind = true): array
    {
        $assignment = Assignment::factory()->create([
            'school_id' => $f['school']->id, 'class_subject_id' => $f['subject']->id,
            'class_session_id' => $f['session']->id, 'student_id' => $f['student']->id,
            'created_by' => $f['teacher']->id,
        ]);
        $task = (string) Str::uuid7();
        $submission = Submission::factory()->create([
            'school_id' => $f['school']->id, 'assignment_id' => $assignment->id,
            'student_id' => $f['student']->id, 'status' => 'ai_checked',
            'ai_task_id' => $task, 'ai_feedback' => ['feedback' => 'Original proposal'], 'submitted_at' => now(),
        ]);
        $facts = new HomeworkOwnerFacts($task);
        if ($bind) {
            $facts->bind();
        }

        return [$submission, $facts];
    }

    private function race(string $winner): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f, $winner): void {
            [$submission, $facts] = $this->submission($f);
            OwnerRuntimeFixture::connect();
            self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
            DB::beginTransaction();
            if ($winner === 'confirm') {
                app(ConfirmAiCheck::class)->confirm($submission->id, $f['teacher']->id, '5');
            } else {
                app(RejectAiCheck::class)->reject($submission->id, $f['teacher']->id, 'decline');
            }
            $script = <<<'WORKER'
require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
\Edufy\Testing\ServiceWorker::boot([
    'SchoolOrg\\Tests\\' => $argv[1].'/modules/school/SchoolOrg/tests',
    'Journal\\Tests\\' => $argv[1].'/modules/school/Journal/tests',
]);
\Edufy\Testing\OwnerRuntimeFixture::connect();
if (\Illuminate\Support\Facades\DB::selectOne('SELECT session_user AS login')->login !== 'school_runtime') { throw new \RuntimeException('Worker is not runtime LOGIN.'); }
$facts = new \Journal\Tests\Support\HomeworkOwnerFacts($argv[5]);
$facts->bind();
\Journal\Tests\Support\ScriptedFiles::current();
\Journal\Tests\Support\ScriptedAccountHistory::current();
\SchoolOrg\Tests\Support\SchoolPolicy::forEverySchool();
\Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', 'edufy-native-homework-worker', false)");
app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(new \Edufy\Kernel\Tenancy\TenantKey('school', $argv[2]), function () use ($argv, $facts): void {
    try {
        if ($argv[6] === 'confirm') {
            app(\Journal\Application\Homework\ConfirmAiCheck::class)->confirm($argv[3], $argv[4], '5');
        } else {
            app(\Journal\Application\Homework\RejectAiCheck::class)->reject($argv[3], $argv[4], 'decline');
        }
        throw new \RuntimeException('Losing command unexpectedly succeeded.');
    } catch (\Journal\Contracts\JournalException $error) {
        echo json_encode(['login' => 'school_runtime', 'calls' => $facts->calls, 'denied' => $error->getMessage()], JSON_THROW_ON_ERROR);
    }
});
WORKER;
            $worker = new Process([PHP_BINARY, '-r', $script, dirname(base_path(), 2), $f['school']->id, $submission->id, $f['teacher']->id, $submission->ai_task_id, $winner === 'confirm' ? 'reject' : 'confirm'], base_path(), timeout: 30);
            $worker->start();
            try {
                $blocked = false;
                $deadline = microtime(true) + 15;
                do {
                    DB::select('SELECT pg_stat_clear_snapshot()');
                    $blocked = DB::selectOne("SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE datname = current_database() AND application_name = 'edufy-native-homework-worker' AND wait_event_type = 'Lock') AS waiting")->waiting;
                    if ($blocked || ! $worker->isRunning()) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                self::assertTrue($blocked, $worker->getErrorOutput().$worker->getOutput());
                DB::commit();
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $answer = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('school_runtime', $answer['login']);
                self::assertSame([], $answer['calls']);
                self::assertNotEmpty($answer['denied']);
                self::assertCount(1, $facts->calls);
                $fresh = $submission->fresh();
                $marks = Mark::query()->where('submission_id', $submission->id)->get();
                self::assertSame($winner === 'confirm' ? 'returned' : 'teacher_reviewed', $fresh->status->value);
                self::assertSame($winner === 'confirm' ? $submission->ai_task_id : null, $fresh->ai_task_id);
                self::assertCount($winner === 'confirm' ? 1 : 0, $marks);
                if ($winner === 'confirm') {
                    self::assertSame($marks->first()->id, $fresh->mark_id);
                    self::assertSame('ai_confirmed', $marks->first()->source->value);
                    self::assertSame($submission->ai_task_id, $marks->first()->ai_task_id);
                }
                self::assertSame([], app(HomeworkIntegrityScan::class)->returnedSubmissionIdsMissingMark());
                self::assertSame([], app(HomeworkIntegrityScan::class)->brokenAiConfirmedMarkIds());
            } finally {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
        });
    }
}
