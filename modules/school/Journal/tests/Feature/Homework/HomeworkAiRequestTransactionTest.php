<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Homework;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Journal\Application\Homework\RequestAiCheck;
use Journal\Application\Homework\ReviewAndReturn;
use Journal\Application\Ports\Ai\AgentRunHandle;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\AiCheckPort;
use Journal\Contracts\JournalException;
use Journal\Contracts\SubmissionWriter;
use Journal\Domain\Events\HomeworkSubmitted;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Infrastructure\Unavailable\AiAgentRunner;
use Journal\Tests\Feature\Marks\JournalFixture;
use Journal\Tests\Support\HomeworkOwnerFacts;
use SchoolOrg\Tests\Support\AuditRecord;
use SchoolOrg\Tests\Support\CanonicalAccount;
use SchoolOrg\Tests\Support\OutboxEvent;
use Symfony\Component\Process\Process;

final class HomeworkAiRequestTransactionTest extends ServiceTestCase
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

    public function test_auto_request_waits_for_outer_commit_and_rollback_discards_intent_and_outbox(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f, 'assigned', 'auto_on_submit');
            $calls = 0;
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->once()->andReturnUsing(function (AgentRunRequest $request) use ($submission, $task, &$calls): AgentRunHandle {
                $calls++;
                self::assertSame(0, DB::transactionLevel());
                $fresh = $submission->fresh();
                self::assertSame('submitted', $fresh->status->value);
                self::assertSame('prepared', $fresh->ai_check_intent['state']);
                self::assertSame($fresh->ai_check_intent['operation_id'], $request->operationId);
                self::assertSame('Answer', $request->input['content_text']);
                self::assertTrue(OutboxEvent::query()->where('name', 'journal.homework.submitted')->get()
                    ->contains(fn ($event): bool => $event->payload['submission_id'] === $submission->id));

                return new AgentRunHandle($task, 'awaiting_confirmation');
            });
            app()->instance(AgentRunner::class, $runner);
            $events = OutboxEvent::query()->count();
            DB::beginTransaction();
            app(SubmissionWriter::class)->submit($submission->id, $f['student']->id, 'Rolled back');
            self::assertSame(0, $calls);
            self::assertSame('prepared', $submission->fresh()->ai_check_intent['state']);
            DB::rollBack();
            self::assertSame('assigned', $submission->fresh()->status->value);
            self::assertNull($submission->fresh()->ai_check_intent);
            self::assertNull($submission->fresh()->content_text);
            self::assertSame($events, OutboxEvent::query()->count());

            DB::beginTransaction();
            app(SubmissionWriter::class)->submit($submission->id, $f['student']->id, 'Answer');
            self::assertSame(0, $calls);
            DB::commit();
            self::assertSame(1, $calls);
            self::assertSame('ai_checked', $submission->fresh()->status->value);
            self::assertSame('applied', $submission->fresh()->ai_check_intent['state']);
        });
    }

    public function test_submission_event_failure_rolls_back_intent_before_any_ai_call(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission] = $this->submission($f, 'assigned', 'auto_on_submit');
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldNotReceive('run');
            app()->instance(AgentRunner::class, $runner);
            app()->instance(EventBus::class, new class(app(EventBus::class)) implements EventBus
            {
                public function __construct(private EventBus $inner) {}

                public function publish(DomainEvent $event): void
                {
                    if ($event instanceof HomeworkSubmitted) {
                        throw new \RuntimeException('submission event failed');
                    }
                    $this->inner->publish($event);
                }
            });
            $before = $submission->fresh()->getAttributes();
            $events = OutboxEvent::query()->count();
            $audits = AuditRecord::query()->count();
            try {
                app(SubmissionWriter::class)->submit($submission->id, $f['student']->id, 'Answer');
                self::fail('Failed submission committed.');
            } catch (\RuntimeException $error) {
                self::assertSame('submission event failed', $error->getMessage());
            }
            self::assertSame($before, $submission->fresh()->getAttributes());
            self::assertSame($events, OutboxEvent::query()->count());
            self::assertSame($audits, AuditRecord::query()->count());
        });
    }

    public function test_unknown_auto_outcome_keeps_committed_submission_and_replays_frozen_intent(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f, 'assigned', 'auto_on_submit');
            $requests = [];
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->twice()->andReturnUsing(function (AgentRunRequest $request) use (&$requests, $task): AgentRunHandle {
                self::assertSame(0, DB::transactionLevel());
                $requests[] = $request;
                if (count($requests) === 1) {
                    throw new CapabilityUnavailable('school.ai.agent_runner.run', 'ai', 'wire:timeout:unknown');
                }

                return new AgentRunHandle($task, 'awaiting_confirmation', reused: true);
            });
            app()->instance(AgentRunner::class, $runner);
            app(SubmissionWriter::class)->submit($submission->id, $f['student']->id, 'Answer');
            self::assertSame('submitted', $submission->fresh()->status->value);
            self::assertNull($submission->fresh()->ai_task_id);
            self::assertSame('unknown', $submission->fresh()->ai_check_intent['state']);
            self::assertSame(1, AuditRecord::query()->where('action', 'journal.homework.ai_unavailable')->where('object_id', $submission->id)->count());
            Assignment::query()->whereKey($submission->assignment_id)->update(['description' => 'Edited later']);
            app(AiCheckPort::class)->request($submission->id, $f['student']->id);
            app(AiCheckPort::class)->request($submission->id, $f['student']->id);
            self::assertSame(get_object_vars($requests[0]), get_object_vars($requests[1]));
            self::assertNotNull($requests[0]->operationId);
            self::assertSame('Original assignment', $requests[1]->input['assignment_description']);
            self::assertSame('applied', $submission->fresh()->ai_check_intent['state']);
            self::assertSame($task, $submission->fresh()->ai_task_id);
        });
    }

    public function test_unknown_teacher_request_replays_identical_serialized_payload_after_recreation(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f);
            $submission->update(['answers' => ['z' => 'last', 'a' => ['y' => 2, 'x' => 1]]]);
            $payloads = [];
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->twice()->andReturnUsing(function (AgentRunRequest $request) use (&$payloads, $task): AgentRunHandle {
                self::assertSame(0, DB::transactionLevel());
                $payloads[] = json_encode($request, JSON_THROW_ON_ERROR);
                if (count($payloads) === 1) {
                    throw new CapabilityUnavailable('school.ai.agent_runner.run', 'ai', 'wire:timeout:unknown');
                }

                return new AgentRunHandle($task, 'awaiting_confirmation', reused: true);
            });
            app()->instance(AgentRunner::class, $runner);
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::fail('Lost reply was treated as a completed request.');
            } catch (CapabilityUnavailable) {
                self::assertSame('unknown', $submission->fresh()->ai_check_intent['state']);
            }
            app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
            self::assertSame($payloads[0], $payloads[1]);
            self::assertSame('applied', $submission->fresh()->ai_check_intent['state']);
        });
    }

    public function test_preview_read_failure_keeps_answered_handle_and_retry_does_not_run_again(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task, $facts] = $this->submission($f);
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->once()->andReturn(new AgentRunHandle($task, 'awaiting_confirmation'));
            app()->instance(AgentRunner::class, $runner);
            $reader = \Mockery::mock(AgentTaskReader::class);
            $reader->shouldReceive('isAwaitingConfirmation')->once()->with($task)->andReturnUsing(function (): bool {
                self::assertSame(0, DB::transactionLevel());

                return true;
            });
            $reader->shouldReceive('output')->once()->with($task)->andThrow(new \RuntimeException('lost preview'));
            app()->instance(AgentTaskReader::class, $reader);
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::fail('Missing preview was applied.');
            } catch (\RuntimeException $error) {
                self::assertSame('lost preview', $error->getMessage());
            }
            self::assertSame('accepted', $submission->fresh()->ai_check_intent['state']);
            self::assertSame($task, $submission->fresh()->ai_check_intent['handle']['task_id']);
            self::assertNull($submission->fresh()->ai_task_id);
            self::assertSame('submitted', $submission->fresh()->status->value);
            $facts->bind();
            app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
            self::assertSame('ai_checked', $submission->fresh()->status->value);
        });
    }

    public function test_local_transition_failure_rolls_back_preview_but_keeps_handle_for_recovery(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f);
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->once()->andReturn(new AgentRunHandle($task, 'awaiting_confirmation'));
            app()->instance(AgentRunner::class, $runner);
            $machine = app(StateMachinePort::class);
            $failing = \Mockery::mock(StateMachinePort::class);
            $failing->shouldReceive('fire')->once()->andReturnUsing(function (...$args) use ($machine): void {
                $machine->fire(...$args);
                throw new \RuntimeException('local transition failed');
            });
            app()->instance(StateMachinePort::class, $failing);
            $audits = AuditRecord::query()->count();
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::fail('Failed transition persisted a partial preview.');
            } catch (\RuntimeException $error) {
                self::assertSame('local transition failed', $error->getMessage());
            }
            $fresh = $submission->fresh();
            self::assertSame('submitted', $fresh->status->value);
            self::assertNull($fresh->ai_task_id);
            self::assertNull($fresh->ai_feedback);
            self::assertNull($fresh->ai_suggested_value);
            self::assertSame('accepted', $fresh->ai_check_intent['state']);
            self::assertSame($task, $fresh->ai_check_intent['handle']['task_id']);
            self::assertSame($audits, AuditRecord::query()->count());
            app()->instance(StateMachinePort::class, $machine);
            app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
            self::assertSame('applied', $submission->fresh()->ai_check_intent['state']);
            self::assertSame('ai_checked', $submission->fresh()->status->value);
        });
    }

    public function test_authority_is_required_even_for_duplicates_and_open_transactions_refuse_dispatch(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f);
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->once()->andReturn(new AgentRunHandle($task, 'awaiting_confirmation'));
            app()->instance(AgentRunner::class, $runner);
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['student']->id);
                self::fail('A student requested teacher-only AI.');
            } catch (JournalException) {
                self::assertNull($submission->fresh()->ai_check_intent);
            }
            DB::beginTransaction();
            try {
                app(AiCheckPort::class)->request($submission->id, $f['teacher']->id);
                self::fail('Dispatched inside an enclosing transaction.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('after the SQL transaction commits', $error->getMessage());
                self::assertNull($submission->fresh()->ai_check_intent);
            } finally {
                DB::rollBack();
            }
            app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
            $f['subject']->update(['teacher_id' => CanonicalAccount::factory()->create()->id]);
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::fail('A former teacher replayed an applied request.');
            } catch (JournalException) {
                self::assertSame('applied', $submission->fresh()->ai_check_intent['state']);
            }
        });
    }

    public function test_manual_return_during_ai_call_is_not_overwritten_by_late_preview(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f);
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->once()->andReturnUsing(function () use ($f, $submission, $task): AgentRunHandle {
                self::assertSame(0, DB::transactionLevel());
                app(ReviewAndReturn::class)->return($submission->id, $f['teacher']->id, '3', 'Manual review');

                return new AgentRunHandle($task, 'awaiting_confirmation');
            });
            app()->instance(AgentRunner::class, $runner);
            app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
            $fresh = $submission->fresh();
            self::assertSame('returned', $fresh->status->value);
            self::assertNotNull($fresh->mark_id);
            self::assertSame('Manual review', $fresh->teacher_feedback);
            self::assertNull($fresh->ai_task_id);
            self::assertNull($fresh->ai_feedback);
            self::assertSame('superseded', $fresh->ai_check_intent['state']);
            self::assertSame($task, $fresh->ai_check_intent['handle']['task_id']);
        });
    }

    public function test_concurrent_runtime_requests_share_committed_intent_without_holding_sql_locks(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f);
            OwnerRuntimeFixture::connect();
            self::assertSame('school_runtime', DB::selectOne('SELECT session_user AS login')->login);
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->once()->andReturnUsing(function (AgentRunRequest $request) use ($f, $submission, $task): AgentRunHandle {
                self::assertSame(0, DB::transactionLevel());
                $script = <<<'WORKER'
require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
\Edufy\Testing\ServiceWorker::boot([
    'SchoolOrg\\Tests\\' => $argv[1].'/modules/school/SchoolOrg/tests',
    'Journal\\Tests\\' => $argv[1].'/modules/school/Journal/tests',
]);
\Edufy\Testing\OwnerRuntimeFixture::connect();
\SchoolOrg\Tests\Support\SchoolPolicy::forEverySchool();
(new \Journal\Tests\Support\HomeworkOwnerFacts($argv[5], ['preview' => ['ai_feedback' => ['Worker preview']]]))->bind();
app()->instance(\Journal\Application\Ports\Ai\AgentRunner::class, new class($argv[5], $argv[6]) implements \Journal\Application\Ports\Ai\AgentRunner {
    public function __construct(private string $task, private string $operation) {}
    public function run(\Journal\Application\Ports\Ai\AgentRunRequest $request): \Journal\Application\Ports\Ai\AgentRunHandle {
        if (\Illuminate\Support\Facades\DB::transactionLevel() !== 0 || $request->operationId !== $this->operation) {
            throw new \RuntimeException('Transaction or operation mismatch.');
        }
        return new \Journal\Application\Ports\Ai\AgentRunHandle($this->task, 'awaiting_confirmation', reused: true);
    }
});
app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(new \Edufy\Kernel\Tenancy\TenantKey('school', $argv[2]), function () use ($argv): void {
    $before = \Journal\Domain\Models\Submission::query()->findOrFail($argv[3])->ai_check_intent;
    app(\Journal\Contracts\AiCheckPort::class)->request($argv[3], $argv[4]);
    echo json_encode(['operation_id' => $before['operation_id'], 'state' => $before['state'],
        'login' => \Illuminate\Support\Facades\DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
});
WORKER;
                $worker = new Process([PHP_BINARY, '-r', $script, dirname(base_path(), 2), $f['school']->id,
                    $submission->id, $f['teacher']->id, $task, $request->operationId], base_path(), timeout: 15);
                self::assertSame(0, $worker->run(), $worker->getErrorOutput().$worker->getOutput());
                $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(['operation_id' => $request->operationId, 'state' => 'prepared', 'login' => 'school_runtime'], $result);

                return new AgentRunHandle($task, 'awaiting_confirmation');
            });
            app()->instance(AgentRunner::class, $runner);
            app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
            $fresh = $submission->fresh();
            self::assertSame('ai_checked', $fresh->status->value);
            self::assertSame($task, $fresh->ai_task_id);
            self::assertSame(['Worker preview'], $fresh->ai_feedback);
            self::assertSame('applied', $fresh->ai_check_intent['state']);
        });
    }

    public function test_conflicting_tasks_for_one_operation_do_not_replace_the_first_answer(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission, $task] = $this->submission($f);
            $operations = [];
            $runner = \Mockery::mock(AgentRunner::class);
            $runner->shouldReceive('run')->twice()->andReturnUsing(function (AgentRunRequest $request) use (&$operations, $f, $submission, $task): AgentRunHandle {
                self::assertSame(0, DB::transactionLevel());
                $operations[] = $request->operationId;
                if (count($operations) === 1) {
                    app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);

                    return new AgentRunHandle((string) Str::uuid7(), 'awaiting_confirmation');
                }

                return new AgentRunHandle($task, 'awaiting_confirmation');
            });
            app()->instance(AgentRunner::class, $runner);
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::fail('Conflicting tasks were silently accepted.');
            } catch (JournalException $error) {
                self::assertSame('AI returned conflicting tasks for one operation.', $error->getMessage());
            }
            self::assertSame($operations[0], $operations[1]);
            self::assertSame($task, $submission->fresh()->ai_task_id);
            self::assertSame($task, $submission->fresh()->ai_check_intent['handle']['task_id']);
            self::assertSame('applied', $submission->fresh()->ai_check_intent['state']);
        });
    }

    public function test_school_request_header_cannot_enable_default_ai_or_enter_the_saved_intent(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission] = $this->submission($f);
            $credential = 'school-request-secret-'.bin2hex(random_bytes(16));
            app('request')->headers->set('X-Actor-Credential', $credential);
            self::assertFalse(app()->bound(PrincipalDirectory::class));
            self::assertInstanceOf(AiAgentRunner::class, app(AgentRunner::class));
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::fail('An unverified request header enabled AI.');
            } catch (CapabilityUnavailable $error) {
                self::assertSame('school.ai.agent_runner.run', $error->operation);
            }
            $intent = $submission->fresh()->ai_check_intent;
            self::assertTrue(Str::isUuid($intent['operation_id']));
            self::assertSame('unknown', $intent['state']);
            self::assertSame($f['school']->id, $intent['request']['schoolId']);
            self::assertSame($f['teacher']->id, $intent['request']['initiatedBy']);
            self::assertNull($intent['handle']);
            app('request')->headers->remove('X-Actor-Credential');
            try {
                app(RequestAiCheck::class)->request($submission->id, $f['teacher']->id);
                self::fail('A saved actor ID enabled a credential-free retry.');
            } catch (CapabilityUnavailable) {
                self::assertSame($intent, $submission->fresh()->ai_check_intent);
            }
            self::assertSame('submitted', $submission->fresh()->status->value);
            self::assertNull($submission->fresh()->ai_task_id);
            self::assertNull($submission->fresh()->mark_id);
            $audits = AuditRecord::query()->where('object_id', $submission->id)->get()->toJson();
            self::assertStringNotContainsString($credential, json_encode($intent, JSON_THROW_ON_ERROR).$audits);
            self::assertArrayNotHasKey('actor_credential', $intent);
        });
    }

    public function test_auto_submission_without_ai_credential_commits_once_and_schedules_no_background_retry(): void
    {
        $f = JournalFixture::make();
        JournalFixture::run($f, function () use ($f): void {
            [$submission] = $this->submission($f, 'assigned', 'auto_on_submit');
            $queue = Queue::fake();
            app(SubmissionWriter::class)->submit($submission->id, $f['student']->id, 'Saved answer');
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('submitted', $submission->fresh()->status->value);
            self::assertSame('Saved answer', $submission->fresh()->content_text);
            self::assertSame('unknown', $submission->fresh()->ai_check_intent['state']);
            self::assertNull($submission->fresh()->ai_check_intent['handle']);
            self::assertNull($submission->fresh()->ai_task_id);
            self::assertSame(1, AuditRecord::query()->where('action', 'journal.homework.ai_unavailable')->where('object_id', $submission->id)->count());
            $queue->assertNothingPushed();
        });
    }

    private function submission(array $f, string $status = 'submitted', string $mode = 'on_teacher_request'): array
    {
        $assignment = Assignment::factory()->create([
            'school_id' => $f['school']->id, 'class_subject_id' => $f['subject']->id,
            'class_session_id' => $f['session']->id, 'student_id' => $f['student']->id,
            'created_by' => $f['teacher']->id, 'term_id' => $f['term']->id, 'description' => 'Original assignment',
        ]);
        $submission = Submission::factory()->create([
            'school_id' => $f['school']->id, 'assignment_id' => $assignment->id, 'term_id' => $f['term']->id,
            'student_id' => $f['student']->id, 'status' => $status,
        ]);
        app(SettingsPort::class)->put('ai.homework_check_mode', 'class_subject', $f['subject']->id, $mode);
        $task = (string) Str::uuid7();
        $facts = new HomeworkOwnerFacts($task, ['preview' => ['ai_feedback' => ['Original preview'], 'ai_suggested_value' => '5']]);
        $facts->bind();

        return [$submission, $task, $facts];
    }
}
