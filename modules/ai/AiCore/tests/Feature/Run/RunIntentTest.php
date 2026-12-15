<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\EntitlementPort;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Ports\Identity\ConsentRecord;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Platform\ErasureReviewSource;
use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Application\Run\CancelAgentRun;
use AiCore\Application\Run\ConfirmAgentRun;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Run\MaintainRunLeases;
use AiCore\Application\Run\ReconcileRunIntents;
use AiCore\Application\Run\ReconcileRunPayments;
use AiCore\Application\Run\RecordRunIntent;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\RunIntentGate;
use AiCore\Application\Run\SettleRunExecution;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentRunRequest;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Unavailable\CommerceEntitlementPort;
use AiCore\Tests\Support\CommerceEntitlements;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(ServiceTestCase::class, CommittedRunDatabase::class)->group('AiRunIntent');

/** Commerce double at the port: answers in order and records every operation id it was asked with. */
function runIntentCommerce(ReservationAnswer ...$answers): object
{
    $double = new class($answers) implements CommerceReservations
    {
        /** @var list<string> */
        public array $calls = [];

        public array $settlements = [];

        public array $settlementAnswers = [];

        public array $statusAnswers = [];

        public array $statuses = [];

        public ?Closure $onStatus = null;

        public ?Closure $onReserve = null;

        public function status(string $reservationId): ReservationAnswer
        {
            $this->statuses[] = [$reservationId, DB::transactionLevel()];

            $answer = array_shift($this->statusAnswers) ?? ReservationAnswer::unknown('status_unavailable');
            if ($this->onStatus !== null) {
                $hook = $this->onStatus;
                $this->onStatus = null;
                $hook();
            }

            return $answer;
        }

        public function capture(string $operationId, string $reservationId, int $amountMinor): ReservationAnswer
        {
            $this->settlements[] = ['capture', $operationId, $reservationId, $amountMinor, DB::transactionLevel()];

            return array_shift($this->settlementAnswers) ?? ReservationAnswer::unknown('lost_capture_reply');
        }

        public function release(string $operationId, string $reservationId): ReservationAnswer
        {
            $this->settlements[] = ['release', $operationId, $reservationId, DB::transactionLevel()];

            return array_shift($this->settlementAnswers) ?? ReservationAnswer::unknown('lost_release_reply');
        }

        public function renew(string $operationId, string $reservationId, int $leaseSeconds): ReservationAnswer
        {
            throw new LogicException('This admission/settlement double does not implement lease maintenance.');
        }

        /** @param list<ReservationAnswer> $answers */
        public function __construct(private array $answers) {}

        public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
        {
            $this->calls[] = $operationId;
            if ($this->onReserve !== null) {
                ($this->onReserve)();
            }

            return array_shift($this->answers) ?? ReservationAnswer::unknown('no_answer');
        }
    };
    app()->instance(CommerceReservations::class, $double);

    return $double;
}

function runIntentIn(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
}

require_once __DIR__.'/../Lifecycle/support.php';

afterEach(fn () => app(TenantContext::class)->clear());

/** U3: StartAgentRun with commerce bound — intent gate enabled over the given commerce double. */
function runIntentStart(ReservationAnswer ...$answers): object
{
    seedAiTaskLifecycle();
    AiAgent::query()->where('code', AgentCode::LessonSummary->value)->update(['credit_price' => '1.5000']);
    $commerce = runIntentCommerce(...$answers);
    app()->instance(RunIntentGate::class, new RunIntentGate(app(RecordRunIntent::class), app(ReserveRunIntent::class)));
    app()->forgetInstance(AgentRunner::class);
    app()->forgetInstance(StartAgentRun::class);

    return $commerce;
}

/** A real native paid execution; Commerce answers are explicit owner facts, not a money implementation. */
function runIntentDisclosureScenario(bool $withStudent = false): array
{
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $reservation)];
    $school = aiLifecycleSchool();
    $world = InteractiveWorld::bind();
    ErasureRequests::bind();
    $actor = UserRef::create()->id;
    $student = $withStudent ? UserRef::create()->id : null;
    if ($student !== null) {
        $world->consent(actorId: $actor, studentId: $student, schoolId: $school->id, type: 'personal_data');
        $world->consent(actorId: $actor, studentId: $student, schoolId: $school->id, type: 'ai_behavior_analysis');
        $world->consent(actorId: $actor, studentId: $student, schoolId: null, type: 'ai_behavior_analysis');
    }
    $handle = runIntentIn($school->id, fn () => app(AgentRunner::class)->run(new AgentRunRequest(
        agentCode: AgentCode::LessonSummary->value, schoolId: $school->id, input: ['prompt' => 'paid disclosure'],
        subjectType: 'lsn_lessons', subjectId: (string) Str::uuid7(), studentId: $student, initiatedBy: $actor,
    )));
    runIntentIn($school->id, function () use ($school, $handle): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->where('task_id', $handle->taskId)->sole();
        app(ExecuteRunExecution::class)->execute(schoolId: $school->id, executionId: $execution->id);
    });

    return ['school' => $school, 'taskId' => $handle->taskId, 'commerce' => $commerce, 'world' => $world, 'actor' => $actor, 'student' => $student];
}

it('rechecks current Commerce grant for a captured result without recapturing on withdrawal or regrant', function (): void {
    ['school' => $school, 'taskId' => $taskId, 'commerce' => $commerce] = runIntentDisclosureScenario();
    runIntentIn($school->id, function () use ($school, $taskId, $commerce): void {
        $reader = app(AgentTaskReader::class);
        $facts = app(CommerceEntitlements::class);
        expect($reader->output($taskId))->toBeArray()->and($reader->isAttested($taskId))->toBeTrue();
        $facts->disable(schoolId: $school->id, agentCode: 'lesson_summary');
        expect($reader->output($taskId))->toBeNull()->and($reader->isAttested($taskId))->toBeFalse();
        $facts->enable(schoolId: $school->id, agentCode: 'lesson_summary');
        expect($reader->output($taskId))->toBeArray()->and($reader->isAttested($taskId))->toBeTrue()
            ->and($commerce->settlements)->toHaveCount(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('captured');
    });
});

it('refuses an unavailable current entitlement even after capture and retains the private result', function (): void {
    ['school' => $school, 'taskId' => $taskId, 'commerce' => $commerce] = runIntentDisclosureScenario();
    app()->instance(EntitlementPort::class, new CommerceEntitlementPort);
    runIntentIn($school->id, function () use ($taskId, $commerce): void {
        $reader = app(AgentTaskReader::class);
        expect(fn () => $reader->output($taskId))->toThrow(CapabilityUnavailable::class, 'wire_not_configured')
            ->and(fn () => $reader->isAttested($taskId))->toThrow(CapabilityUnavailable::class, 'wire_not_configured');
        expect(DB::table('ai_task_payloads')->where('ai_task_id', $taskId)->value('output'))->not->toBeNull()
            ->and($commerce->settlements)->toHaveCount(1);
    });
});

it('refuses a paid disclosure owner read under a local transaction before calling Commerce', function (): void {
    ['school' => $school, 'taskId' => $taskId] = runIntentDisclosureScenario();
    $owner = Mockery::mock(EntitlementPort::class);
    $owner->shouldNotReceive('isAgentEnabled');
    app()->instance(EntitlementPort::class, $owner);
    runIntentIn($school->id, function () use ($taskId): void {
        $reader = app(AgentTaskReader::class);
        expect(fn () => DB::transaction(fn () => $reader->output($taskId)))->toThrow(LogicException::class, 'outside a local transaction')
            ->and(fn () => DB::transaction(fn () => $reader->isAttested($taskId)))->toThrow(LogicException::class, 'outside a local transaction');
    });
});

it('rechecks current personal consent for paid output as well as owner-command attestation', function (): void {
    ['school' => $school, 'taskId' => $taskId, 'commerce' => $commerce, 'world' => $world, 'actor' => $actor, 'student' => $student] = runIntentDisclosureScenario(withStudent: true);
    runIntentIn($school->id, function () use ($school, $taskId, $commerce, $world, $actor, $student): void {
        $reader = app(AgentTaskReader::class);
        expect($reader->output($taskId))->toBeArray()->and($reader->isAttested($taskId))->toBeTrue();
        $world->consent(actorId: $actor, studentId: $student, schoolId: $school->id, type: 'personal_data', granted: false);
        expect($reader->output($taskId))->toBeNull()->and($reader->isAttested($taskId))->toBeFalse();
        $world->consent(actorId: $actor, studentId: $student, schoolId: $school->id, type: 'personal_data');
        expect($reader->output($taskId))->toBeArray()->and($reader->isAttested($taskId))->toBeTrue()
            ->and($commerce->settlements)->toHaveCount(1);
    });
});

it('refuses new paid tasks that bypass durable admission', function (): void {
    seedAiTaskLifecycle();
    $school = aiLifecycleSchool();
    runIntentIn($school->id, function (): void {
        expect(fn () => app(AiTaskRunWriter::class)->create(payload: ['credits_cost' => '1.0000', 'credit_account_id' => (string) Str::uuid7()], actorId: null))
            ->toThrow(LogicException::class, 'durable Commerce reservation')
            ->and(AiTask::query()->count())->toBe(0);
    });
});

it('retains legacy task state and slot on every automatic terminal money edge', function (): void {
    seedAiTaskLifecycle();
    $school = aiLifecycleSchool();
    $task = aiCreateTask(schoolId: $school->id, attributes: [
        'status' => AiTaskStatus::Running, 'credits_cost' => '1.0000', 'credit_account_id' => (string) Str::uuid7(),
    ]);
    runIntentIn($school->id, function () use ($task): void {
        DB::table('ai_task_slots')->insert(['task_id' => $task->id, 'agent_code' => $task->agent_code,
            'credit_account_id' => $task->credit_account_id, 'estimate' => '1.0000', 'started_at' => now()]);
        $before = AiTask::query()->findOrFail($task->id)->getRawOriginal();
        foreach (['task.complete', 'task.fail', 'task.timeout', 'task.cancel', 'task.reject'] as $edge) {
            expect(fn () => app(AiTaskRunWriter::class)->transitionAction(edge: $edge, snapshot: $before, payload: []))
                ->toThrow(LogicException::class, 'operator review');
        }
        expect(AiTask::query()->findOrFail($task->id)->getRawOriginal())->toBe($before)
            ->and(DB::table('ai_task_slots')->where('task_id', $task->id)->count())->toBe(1);
    });
});

it('refuses provider IO for a queued paid execution without a matching reserved intent', function (bool $legacy): void {
    $commerce = runIntentStart();
    $school = aiLifecycleSchool();
    $llm = Mockery::mock(LlmPort::class);
    $llm->shouldNotReceive('complete');
    app()->instance(LlmPort::class, $llm);
    $task = aiCreateTask(schoolId: $school->id, attributes: [
        'status' => AiTaskStatus::Queued, 'credits_cost' => '1.0000',
        'credit_account_id' => $legacy ? (string) Str::uuid7() : null,
        'reservation_id' => $legacy ? null : (string) Str::uuid7(),
    ]);
    runIntentIn($school->id, function () use ($school, $task, $commerce): void {
        $execution = AiRunExecution::query()->create(['school_id' => $school->id, 'task_id' => $task->id,
            'agent_code' => $task->agent_code, 'prompt' => 'never send', 'state' => AiRunExecution::QUEUED]);
        app(ExecuteRunExecution::class)->execute(schoolId: $school->id, executionId: $execution->id);
        app(ExecuteRunExecution::class)->execute(schoolId: $school->id, executionId: $execution->id);
        $saved = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id);
        expect($saved->state)->toBe(AiRunExecution::UNCERTAIN)->and($saved->reason)->toBe('payment_not_reserved_operator_needed')
            ->and($saved->result)->toBeNull()->and($commerce->calls)->toBe([])->and($commerce->settlements)->toBe([])
            ->and(AiTask::query()->findOrFail($task->id)->status)->toBe(AiTaskStatus::Queued);
    });
})->with(['legacy account' => true, 'dangling reservation' => false]);

it('rejects subminor negative scientific and overflowing admission quotes before recording or reserving', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce();
    runIntentIn($school->id, function () use ($school, $commerce): void {
        $gate = app(RunIntentGate::class);
        foreach (['0.00001', '1.00001', '-0.0001', '-1.0000', '1e3', '+1.0000', ' 1.0000', '922337203685477.5808'] as $estimate) {
            expect(fn () => $gate->admit($school->id, 'lesson_summary', $estimate))->toThrow(ValidationException::class);
        }
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(0)->and($commerce->calls)->toBe([]);
    });
});

it('admits exact minor unit boundaries and keeps the original quote on operation retries', function (): void {
    $school = SchoolRef::create();
    $reservation = (string) Str::uuid7();
    $commerce = runIntentCommerce(
        ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()),
        ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()),
    );
    runIntentIn($school->id, function () use ($school, $commerce): void {
        $gate = app(RunIntentGate::class);
        expect($gate->admit($school->id, 'lesson_summary', '0.0000'))->toBeNull();
        $operation = (string) Str::uuid7();
        $minor = $gate->admit($school->id, 'lesson_summary', '0.0001', operationId: $operation, requestHash: 'same-request');
        $retry = $gate->admit($school->id, 'lesson_summary', '0.0000', operationId: $operation, requestHash: 'same-request');
        $maximum = $gate->admit($school->id, 'lesson_summary', '922337203685477.5807');
        expect($minor->amount_minor)->toBe(1)->and($retry->id)->toBe($minor->id)
            ->and($retry->amount_minor)->toBe(1)->and($maximum->amount_minor)->toBe(PHP_INT_MAX)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(2)->and($commerce->calls)->toHaveCount(2);
    });
});

it('refuses unkeyed admission and intent recording under caller SQL before owner IO', function (): void {
    $commerce = runIntentStart();
    $school = aiLifecycleSchool();
    $entitlements = Mockery::mock(EntitlementPort::class);
    $entitlements->shouldNotReceive('isAgentEnabled');
    app()->instance(EntitlementPort::class, $entitlements);
    runIntentIn($school->id, function () use ($school, $commerce): void {
        expect(fn () => DB::transaction(fn () => app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, []))))
            ->toThrow(LogicException::class, 'outside a local transaction')
            ->and(fn () => DB::transaction(fn () => app(RecordRunIntent::class)->execute($school->id, 'lesson_summary', 'school:'.$school->id, 1)))
            ->toThrow(LogicException::class, 'outside a caller transaction');
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(0)
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(0)->and($commerce->calls)->toBe([]);
    });
});

it('persists exact bigint credit boundaries through native task admission and replay', function (): void {
    $commerce = runIntentStart(...array_map(
        fn (): ReservationAnswer => ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()),
        range(1, 3),
    ));
    $school = aiLifecycleSchool();
    $llm = Mockery::mock(LlmPort::class);
    $llm->shouldNotReceive('complete');
    app()->instance(LlmPort::class, $llm);
    runIntentIn($school->id, function () use ($school, $commerce): void {
        foreach (['0.0001' => 1, '900719925474.0993' => 9007199254740993, '922337203685477.5807' => PHP_INT_MAX] as $estimate => $amountMinor) {
            $operation = (string) Str::uuid7();
            $request = new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'exact credit admission'], estimate: $estimate, operationId: $operation);
            $handle = app(AgentRunner::class)->run($request);
            $task = AiTask::query()->findOrFail($handle->taskId);
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->where('operation_id', $operation)->sole();
            $replay = app(AgentRunner::class)->run($request);
            expect($task->estimate)->toBe($estimate)->and($task->credits_cost)->toBe($estimate)
                ->and($intent->amount_minor)->toBe($amountMinor)->and($intent->task_id)->toBe($task->id)
                ->and($task->reservation_id)->toBe($intent->reservation_id)
                ->and($replay->taskId)->toBe($handle->taskId)->and($replay->reused)->toBeTrue()
                ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->where('task_id', $task->id)->sole()->state)->toBe(AiRunExecution::QUEUED);
        }
        expect($commerce->calls)->toHaveCount(3)->and(AiTask::query()->count())->toBe(3);
    });
});

it('widens existing task quotes losslessly and refuses narrowing either oversized credit column', function (): void {
    runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    runIntentIn($school->id, function () use ($school): void {
        $handle = app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'migration custody'], estimate: '99999999.9999'));
        $migration = require dirname((new ReflectionClass(AiTask::class))->getFileName(), 4).'/database/migrations/2026_10_28_040000_widen_ai_task_credit_amounts.php';
        $migration->down();
        $migration->up();
        $task = AiTask::query()->findOrFail($handle->taskId);
        expect($task->estimate)->toBe('99999999.9999')->and($task->credits_cost)->toBe('99999999.9999');
        foreach (['estimate', 'credits_cost'] as $column) {
            // Exercise physical migration safety through the run PDO, as in RunOperationBindingMigrationTest.
            // Application guards deliberately refuse arbitrary quote updates; their configuration stays intact.
            $statement = DB::connection()->getPdo()->prepare('UPDATE ai_tasks SET estimate = ?, credits_cost = ? WHERE id = ? AND school_id = ?');
            $statement->execute([
                $column === 'estimate' ? '922337203685477.5807' : '99999999.9999',
                $column === 'credits_cost' ? '922337203685477.5807' : '99999999.9999',
                $task->id, $school->id,
            ]);
            try {
                $migration->down();
                test()->fail('Rollback discarded a quote outside the old precision.');
            } catch (QueryException $error) {
                expect($error->errorInfo[0])->toBe('22003');
            }
            $stored = AiTask::query()->findOrFail($task->id);
            expect($stored->{$column})->toBe('922337203685477.5807');
            // Prove the other column was not narrowed before PostgreSQL refused the rollback.
            $other = $column === 'estimate' ? 'credits_cost' : 'estimate';
            $statement = DB::connection()->getPdo()->prepare('UPDATE ai_tasks SET '.$other.' = ? WHERE id = ? AND school_id = ?');
            $statement->execute(['922337203685477.5807', $task->id, $school->id]);
            expect(AiTask::query()->findOrFail($task->id)->{$other})->toBe('922337203685477.5807');
        }
    });
});

it('stops pending and unknown reserves at the replay cutoff without replacing their identities', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce();
    runIntentIn($school->id, function () use ($school, $commerce): void {
        $pending = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'school:'.$school->id, 10000);
        $unknown = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'school:'.$school->id, 20000);
        $unknown = app(ReserveRunIntent::class)->execute($school->id, $unknown->id);
        expect($unknown->state)->toBe(AiRunIntent::UNKNOWN)->and($commerce->calls)->toBe([$unknown->operation_id]);
        $this->travel(ReserveRunIntent::REPLAY_DAYS)->days();
        $pendingResult = app(ReserveRunIntent::class)->execute($school->id, $pending->id);
        $report = app(ReconcileRunIntents::class)->execute($school->id);
        $unknownResult = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->findOrFail($unknown->id);
        app(ReserveRunIntent::class)->execute($school->id, $unknown->id);
        expect($pendingResult->state)->toBe(AiRunIntent::PENDING)->and($pendingResult->reason)->toBe('operator_needed')
            ->and($pendingResult->attempts)->toBe(0)->and($pendingResult->operation_id)->toBe($pending->operation_id)
            ->and($unknownResult->state)->toBe(AiRunIntent::UNKNOWN)->and($unknownResult->reason)->toBe('operator_needed')
            ->and($unknownResult->attempts)->toBe(1)->and($unknownResult->operation_id)->toBe($unknown->operation_id)
            ->and($report)->toBe(['retried' => 0, 'operator_needed' => 1])
            ->and($commerce->calls)->toBe([$unknown->operation_id]);
    });
});

it('still retries a recent unknown reserve with its committed exact quote', function (): void {
    $school = SchoolRef::create();
    $reservation = (string) Str::uuid7();
    $commerce = runIntentCommerce(ReservationAnswer::unknown('lost reply'),
        ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    runIntentIn($school->id, function () use ($school, $commerce, $reservation): void {
        $operation = (string) Str::uuid7();
        $gate = app(RunIntentGate::class);
        expect(fn () => $gate->admit($school->id, 'lesson_summary', '900719925474.0993', operationId: $operation, requestHash: 'unchanged'))
            ->toThrow(ValidationException::class);
        $this->travel(ReserveRunIntent::REPLAY_DAYS - 1)->days();
        $intent = $gate->admit($school->id, 'lesson_summary', '0.0000', operationId: $operation, requestHash: 'unchanged');
        expect($intent->reservation_id)->toBe($reservation)->and($intent->amount_minor)->toBe(9007199254740993)
            ->and($commerce->calls)->toBe([$operation, $operation]);
    });
});

it('commits the intent before commerce is asked, with a fresh operation id and pending state', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce();

    $intent = runIntentIn($school->id, fn (): AiRunIntent => app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000, consentRef: 'consent:1', dataRef: 'data:1'));

    expect($intent->state)->toBe(AiRunIntent::PENDING)
        ->and($intent->operation_id)->toBeUuid()
        ->and($intent->consent_ref)->toBe('consent:1')
        ->and($commerce->calls)->toBe([]);
});

it('persists a reservation and keeps only its id', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(ReservationAnswer::reserved('01920000-0000-7000-8000-000000000001', '2026-10-15T12:15:00Z'));

    $intent = runIntentIn($school->id, function () use ($school): AiRunIntent {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);

        return app(ReserveRunIntent::class)->execute($school->id, $intent->id);
    });

    expect($intent->state)->toBe(AiRunIntent::RESERVED)
        ->and($intent->reservation_id)->toBe('01920000-0000-7000-8000-000000000001')
        ->and($commerce->calls)->toBe([$intent->operation_id]);
});

it('records a rejection with the commerce reason and does not ask again', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(ReservationAnswer::rejected('commerce.insufficient_credits'));

    $intent = runIntentIn($school->id, function () use ($school): AiRunIntent {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        app(ReserveRunIntent::class)->execute($school->id, $intent->id);

        return app(ReserveRunIntent::class)->execute($school->id, $intent->id);
    });

    expect($intent->state)->toBe(AiRunIntent::REJECTED)
        ->and($intent->reason)->toBe('commerce.insufficient_credits')
        ->and($commerce->calls)->toHaveCount(1);
});

it('keeps an unknown answer durable and retries with the same operation id', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(ReservationAnswer::unknown('wire:timeout'), ReservationAnswer::reserved('01920000-0000-7000-8000-000000000002', '2026-10-15T12:15:00Z'));

    [$first, $second] = runIntentIn($school->id, function () use ($school): array {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);

        return [app(ReserveRunIntent::class)->execute($school->id, $intent->id), app(ReserveRunIntent::class)->execute($school->id, $intent->id)];
    });

    expect($first->state)->toBe(AiRunIntent::UNKNOWN)
        ->and($second->state)->toBe(AiRunIntent::RESERVED)
        ->and($second->attempts)->toBe(2)
        ->and($commerce->calls)->toBe([$first->operation_id, $first->operation_id]);
});

it('refuses to call commerce inside a local transaction', function (): void {
    $school = SchoolRef::create();
    runIntentCommerce();

    runIntentIn($school->id, function () use ($school): void {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        expect(fn () => DB::transaction(fn () => app(ReserveRunIntent::class)->execute($school->id, $intent->id)))->toThrow(LogicException::class);
    });
});

it('enforces the state domain and a reservation id on reserved rows in the schema', function (): void {
    $school = SchoolRef::create();

    runIntentIn($school->id, function () use ($school): void {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        expect(fn () => DB::transaction(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($intent->id)->update(['state' => 'reserved'])))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($intent->id)->update(['state' => 'spent'])))->toThrow(QueryException::class);
    });
});

it('reconciles stale unknown intents with the same operation id and hands over to an operator after the attempt cap', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(
        ReservationAnswer::unknown('wire:timeout'),
        ReservationAnswer::reserved('01920000-0000-7000-8000-000000000003', '2026-10-15T12:15:00Z'),
    );

    runIntentIn($school->id, function () use ($school, $commerce): void {
        $healed = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        app(ReserveRunIntent::class)->execute($school->id, $healed->id);
        $stuck = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-2', 10_000);
        AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($stuck->id)->update(['state' => AiRunIntent::UNKNOWN, 'attempts' => ReconcileRunIntents::MAX_ATTEMPTS]);

        $this->travel(ReconcileRunIntents::STALE_SECONDS + 1)->seconds();
        $report = app(ReconcileRunIntents::class)->execute($school->id);

        $healed = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($healed->id)->firstOrFail();
        $stuck = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($stuck->id)->firstOrFail();
        expect($report)->toBe(['retried' => 1, 'operator_needed' => 1])
            ->and($healed->state)->toBe(AiRunIntent::RESERVED)
            ->and($commerce->calls)->toBe([$healed->operation_id, $healed->operation_id])
            ->and($stuck->reason)->toBe('operator_needed')
            ->and(app(ReconcileRunIntents::class)->execute($school->id))->toBe(['retried' => 0, 'operator_needed' => 0]);
    });
});

it('admits a paid run with a reserved intent, links it to the task, and skips free runs', function (): void {
    $commerce = runIntentStart(ReservationAnswer::reserved('01920000-0000-7000-8000-0000000000a1', '2026-10-15T12:15:00Z'));
    $school = aiLifecycleSchool();
    $taskId = (string) Str::uuid7();

    runIntentIn($school->id, function () use ($school, $taskId, $commerce): void {
        $gate = app(RunIntentGate::class);
        expect($gate->admit($school->id, 'lesson_summary', '0.0000'))->toBeNull();

        $intent = $gate->admit($school->id, 'lesson_summary', '1.5000');
        $gate->link($intent, $taskId);

        $stored = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($stored->state)->toBe(AiRunIntent::RESERVED)
            ->and($stored->task_id)->toBe($taskId)
            ->and($stored->amount_minor)->toBe(15_000)
            ->and($commerce->calls)->toBe([$stored->operation_id]);
    });
});

it('creates no task when commerce refuses or does not answer, keeping the intent for reconcile', function (ReservationAnswer $answer, string $state): void {
    runIntentStart($answer);
    $school = aiLifecycleSchool();

    expect(fn () => aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons')))
        ->toThrow(ValidationException::class);

    runIntentIn($school->id, function () use ($school, $state): void {
        expect(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe($state);
    });
})->with([
    'rejected' => [ReservationAnswer::rejected('insufficient_credits'), AiRunIntent::REJECTED],
    'unknown' => [ReservationAnswer::unknown('timeout'), AiRunIntent::UNKNOWN],
]);

it('commits a queued paid task and dispatch without provider IO', function (): void {
    runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $llm = Mockery::mock(LlmPort::class);
    $llm->shouldNotReceive('complete');
    app()->instance(LlmPort::class, $llm);
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        expect($handle->status)->toBe('queued')
            ->and($execution->task_id)->toBe($handle->taskId)
            ->and($execution->state)->toBe('queued')
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->task_id)->toBe($handle->taskId);
    });
});

it('executes once outside SQL locks and persists private response with metering', function (): void {
    runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andReturnUsing(function (string $prompt, array $options) use ($execution, $school): LlmResult {
            expect(DB::transactionLevel())->toBe(0)
                ->and($options['idempotency_key'])->toBe($execution->id)
                ->and($options['max_tokens'])->toBe(4096);
            app(ExecuteRunExecution::class)->execute($school->id, $execution->id);

            return new LlmResult('{"preview":"private"}', 'test-provider', 3, 7, 12);
        });
        app()->instance(LlmPort::class, $llm);
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id);
        expect($execution->state)->toBe('result_ready')
            ->and($execution->result['text'])->toBe('{"preview":"private"}')
            ->and($execution->result['tokensOut'])->toBe(7)
            ->and(DB::table('ai_task_payloads')->where('ai_task_id', $handle->taskId)->value('output'))->toBeNull()
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe('running');
    });
});

it('persists uncertain provider outcomes and refuses blind retries', function (): void {
    runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andThrow(new RuntimeException('lost reply secret prompt'));
        app()->instance(LlmPort::class, $llm);
        $this->artisan('ai:runs:work', ['schoolId' => $school->id])->assertExitCode(0);
        $this->artisan('ai:runs:work', ['schoolId' => $school->id])->assertExitCode(0);
        expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id)->state)->toBe('uncertain')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id)->reason)->toBe('provider_outcome_unknown')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id)->result)->toBeNull();
    });
});

it('marks crashed execution uncertain without replay and refuses a SQL transaction', function (): void {
    runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $worker = app(ExecuteRunExecution::class);
        expect(fn () => DB::transaction(fn () => $worker->execute($school->id, $execution->id)))->toThrow(LogicException::class);
        AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->update([
            'state' => 'running', 'started_at' => now()->subSeconds($worker::STALE_SECONDS + 1),
        ]);
        $worker->execute($school->id, $execution->id);
        expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id)->state)->toBe('uncertain')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->findOrFail($execution->id)->reason)->toBe('worker_lost_operator_needed');
    });
});

it('rolls back task and dispatch on invalid prompt and refuses a foreign tenant', function (): void {
    runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    expect(fn () => aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons', input: ['prompt' => str_repeat('x', 65537)])))->toThrow(LogicException::class);
    runIntentIn($school->id, function () use ($school): void {
        expect(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(0)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->task_id)->toBeNull();
        expect(fn () => app(ExecuteRunExecution::class)->execute((string) Str::uuid7(), (string) Str::uuid7()))->toThrow(LogicException::class);
    });
});

it('captures outside SQL locks before publishing a paid result and replays only local finalization', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $reservation)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        expect(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        app(SettleRunExecution::class)->execute($school->id, $execution->id);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        $task = AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId);
        expect($intent->state)->toBe('captured')
            ->and($intent->settlement_action)->toBe('capture')
            ->and($intent->settlement_outcome)->toBe('confirmed')
            ->and($commerce->settlements)->toBe([['capture', $intent->settlement_operation_id, $intent->reservation_id, 15000, 0]])
            ->and($intent->settlement_operation_id)->not->toBe($intent->operation_id)
            ->and($task->status->value)->toBe('completed')
            ->and($task->tokens_out)->toBeGreaterThan(0)
            ->and(app(AgentTaskReader::class)->output($handle->taskId)['preview'])->toBe('stub')
            ->and(app(AgentTaskReader::class)->isAttested($handle->taskId))->toBeTrue();
    });
});

it('keeps a lost capture reply durable and blocks exposure, cancellation and opposite settlement', function (): void {
    $commerce = runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        app(SettleRunExecution::class)->execute($school->id, $execution->id);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($intent->settlement_outcome)->toBe('unknown')
            ->and($intent->state)->toBe('authorized')
            ->and($intent->settlement_operation_id)->toBe($execution->id)
            ->and($commerce->settlements)->toHaveCount(1)
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull()
            ->and(app(AgentTaskReader::class)->isAttested($handle->taskId))->toBeFalse();
        expect(fn () => app(SettleRunExecution::class)->execute($school->id, $execution->id, 'release'))->toThrow(LogicException::class);
        expect(fn () => app(CancelAgentRun::class)->execute($handle->taskId))->toThrow(LogicException::class);
        expect(fn () => app(AiTaskRunWriter::class)->writeOutput($handle->taskId, ['preview' => 'unpaid']))->toThrow(LogicException::class);
    });
});

it('keeps a captured paid homework proposal unattested until its initiator confirms without another capture', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    AiAgent::query()->where('code', AgentCode::HomeworkCheck->value)->update(['credit_price' => '1.5000']);
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $reservation)];
    $school = aiLifecycleSchool();
    $actor = UserRef::create()->id;
    $handle = aiRunAgent(aiRunRequest($school->id, AgentCode::HomeworkCheck->value, 'jrn_submissions', initiatedBy: $actor));
    runIntentIn($school->id, function () use ($school, $handle, $actor, $commerce): void {
        $reader = app(AgentTaskReader::class);
        expect($reader->isAttested($handle->taskId))->toBeFalse();
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('captured')
            ->and(AiTask::query()->whereKey($handle->taskId)->sole()->status)->toBe(AiTaskStatus::AwaitingConfirmation)
            ->and($reader->isAttested($handle->taskId))->toBeFalse();
        expect(fn () => app(ConfirmAgentRun::class)->confirm($handle->taskId, UserRef::create()->id))->toThrow(ValidationException::class);
        expect($reader->isAttested($handle->taskId))->toBeFalse();
        $outputBefore = $reader->output($handle->taskId);
        expect($outputBefore)->toBeArray()
            ->and($outputBefore['preview']['ai_suggested_value'])->toBe('5');
        app(ConfirmAgentRun::class)->confirm($handle->taskId, $actor);
        expect($reader->isAttested($handle->taskId))->toBeTrue()
            ->and(AiTask::query()->whereKey($handle->taskId)->sole()->status)->toBe(AiTaskStatus::Completed)
            ->and($commerce->settlements)->toHaveCount(1)
            ->and($commerce->settlements[0][4])->toBe(0);
        expect($reader->output($handle->taskId))->toBe($outputBefore);
    });
});

it('persists release before IO and never dispatches the provider after release was selected', function (bool $known): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    if ($known) {
        $commerce->settlementAnswers = [ReservationAnswer::settled('released', $reservation)];
    }
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    $llm = Mockery::mock(LlmPort::class);
    $llm->shouldNotReceive('complete');
    app()->instance(LlmPort::class, $llm);
    runIntentIn($school->id, function () use ($school, $handle, $commerce, $known): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(SettleRunExecution::class)->execute($school->id, $execution->id, 'release');
        app(SettleRunExecution::class)->execute($school->id, $execution->id, 'release');
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($intent->state)->toBe($known ? 'released' : 'reserved')
            ->and($intent->settlement_outcome)->toBe($known ? 'confirmed' : 'unknown')
            ->and($commerce->settlements)->toBe([['release', $intent->settlement_operation_id, $intent->reservation_id, 0]])
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe($known ? 'cancelled' : 'queued')
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
    });
})->with([true, false]);

it('refuses capture before provider completion and settlement inside a SQL transaction', function (): void {
    $commerce = runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        $settle = app(SettleRunExecution::class);
        expect(fn () => $settle->execute($school->id, $execution->id))->toThrow(LogicException::class);
        expect(fn () => DB::transaction(fn () => $settle->execute($school->id, $execution->id, 'release')))->toThrow(LogicException::class);
        expect($commerce->settlements)->toBe([]);
    });
});

it('publishes a free run without a Commerce reservation or legacy credit gate', function (): void {
    $commerce = runIntentStart();
    AiAgent::query()->where('code', AgentCode::LessonSummary->value)->update(['credit_price' => '0']);
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        expect($commerce->calls)->toBe([])->and($commerce->settlements)->toBe([])
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(0)
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe('completed')
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeArray();
    });
});

it('recovers a crash after confirmed capture without repeating Commerce IO or the LLM', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $reservation)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        /** @var StateMachinePort&Mockery\MockInterface $badMachines */
        $badMachines = Mockery::mock(StateMachinePort::class);
        $badMachines->shouldReceive('fire')->once()->andThrow(new RuntimeException('crash in local finalization'));
        $badSettlement = new SettleRunExecution($commerce, $badMachines, app(AiTaskRunWriter::class));
        $worker = new ExecuteRunExecution(app(LlmPort::class), app(StateMachinePort::class), $badSettlement);
        expect(fn () => $worker->execute($school->id, $execution->id))->toThrow(RuntimeException::class);
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('captured')
            ->and(DB::table('ai_task_payloads')->where('ai_task_id', $handle->taskId)->value('output'))->toBeNull();
        expect(fn () => app(CancelAgentRun::class)->execute($handle->taskId))->toThrow(LogicException::class);
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $this->travel(61)->seconds();
        $this->artisan('ai:runs:work', ['schoolId' => $school->id])->assertExitCode(0);
        expect($commerce->settlements)->toHaveCount(1)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe('published')
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeArray();
    });
});

it('recovers confirmed release after a local crash without contacting Commerce or the provider twice', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('released', $reservation)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        /** @var StateMachinePort&Mockery\MockInterface $badMachines */
        $badMachines = Mockery::mock(StateMachinePort::class);
        $badMachines->shouldReceive('fire')->once()->andThrow(new RuntimeException('crash before local cancellation'));
        $settle = new SettleRunExecution($commerce, $badMachines, app(AiTaskRunWriter::class));
        expect(fn () => $settle->execute($school->id, $execution->id, 'release'))->toThrow(RuntimeException::class);
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('released');
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $this->travel(61)->seconds();
        $this->artisan('ai:runs:work', ['schoolId' => $school->id])->assertExitCode(0);
        expect($commerce->settlements)->toHaveCount(1)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe('released')
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe('cancelled');
    });
});

it('reconciles a lost settlement reply by status or retries exactly the saved command outside SQL locks', function (string $action, bool $alreadyApplied): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce, $id, $action, $alreadyApplied): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        if ($action === 'capture') {
            app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        } else {
            app(SettleRunExecution::class)->execute($school->id, $execution->id, 'release');
        }
        $original = $commerce->settlements[0];
        $terminal = $action === 'capture' ? 'captured' : 'released';
        $commerce->statusAnswers = [$alreadyApplied ? ReservationAnswer::settled($terminal, $id) : ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String())];
        $commerce->settlementAnswers = [ReservationAnswer::settled($terminal, $id)];
        $this->travel(61)->seconds();
        $report = app(ReconcileRunPayments::class)->execute($school->id);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($report['confirmed'])->toBe(1)->and($report['retried'])->toBe($alreadyApplied ? 0 : 1)
            ->and($intent->state)->toBe($terminal)->and($intent->reconcile_attempts)->toBe(1)
            ->and($commerce->statuses)->toBe([[$id, 0]])
            ->and($commerce->settlements)->toBe($alreadyApplied ? [$original] : [$original, $original])
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe($action === 'capture' ? 'completed' : 'cancelled');
        if ($action === 'capture') {
            expect(app(AgentTaskReader::class)->output($handle->taskId))->toBeArray();
        }
    });
})->with([['capture', true], ['capture', false], ['release', true], ['release', false]]);

it('compensates an orphan reservation and fences a late task link without a provider call', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentCommerce(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $commerce->statusAnswers = [ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String())];
    $commerce->settlementAnswers = [ReservationAnswer::settled('released', $id)];
    $school = SchoolRef::create();
    runIntentIn($school->id, function () use ($school, $commerce): void {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10000);
        $reserved = app(ReserveRunIntent::class)->execute($school->id, $intent->id);
        $this->travel(61)->seconds();
        $commerce->onStatus = function () use ($school, $reserved): void {
            expect(fn () => app(RunIntentGate::class)->link($reserved, (string) Str::uuid7()))->toThrow(LogicException::class);
            expect(app(ReconcileRunPayments::class)->execute($school->id)['checked'])->toBe(0);
        };
        $report = app(ReconcileRunPayments::class)->execute($school->id);
        expect($report['compensated'])->toBe(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('released')
            ->and($commerce->settlements)->toHaveCount(1);
    });
});

it('backs off and stops unknown settlement retries at the durable attempt cap', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $reconcile = app(ReconcileRunPayments::class);
        for ($i = 1; $i <= $reconcile::MAX_ATTEMPTS; $i++) {
            $this->travel(901)->seconds();
            $report = $reconcile->execute($school->id);
            expect($report['checked'])->toBe(1)->and($reconcile->execute($school->id)['checked'])->toBe(0);
        }
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        $this->travel(901)->seconds();
        expect($reconcile->execute($school->id)['checked'])->toBe(0)
            ->and($intent->reason)->toBe('operator_needed')->and($intent->reconcile_error)->toBe('status_unavailable')
            ->and($intent->reconcile_attempts)->toBe(5)->and($commerce->statuses)->toHaveCount(5)
            ->and($commerce->settlements)->toHaveCount(1)->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
    });
});

it('retains terminal mismatch and retries a known capture through expired custody with the same command', function (string $state): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $commerce, $id, $state, $handle): void {
        app(ExecuteRunExecution::class)->execute($school->id, AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->id);
        $commerce->statusAnswers = [$state === 'expired' ? ReservationAnswer::expired($id) : ReservationAnswer::settled('released', $id)];
        $this->travel(61)->seconds();
        $this->artisan('ai:runs:reconcile', ['schoolId' => $school->id])->assertExitCode(0);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
        if ($state === 'released') {
            expect($intent->reason)->toBe('operator_needed')->and($commerce->settlements)->toHaveCount(1);

            return;
        }
        // Expiry describes a retained hold, not a contradictory terminal owner outcome.
        expect($intent->reason)->toBeNull()->and($commerce->settlements)->toHaveCount(2)
            ->and($commerce->settlements[1][1])->toBe($commerce->settlements[0][1]);
        $commerce->statusAnswers = [ReservationAnswer::expired($id)];
        $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $id)];
        $this->travel(61)->seconds();
        expect(app(ReconcileRunPayments::class)->execute($school->id)['confirmed'])->toBe(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('captured')
            ->and($commerce->settlements[2][1])->toBe($commerce->settlements[0][1])
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->not->toBeNull();
    });
})->with(['released', 'expired']);

it('does not release an uncertain provider outcome or start a provider on an expired lease', function (bool $uncertain): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $commerce, $uncertain): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        if ($uncertain) {
            $llm = Mockery::mock(LlmPort::class);
            $llm->shouldReceive('complete')->once()->andThrow(new RuntimeException('provider reply lost'));
            app()->instance(LlmPort::class, $llm);
            app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
            $this->travel(61)->seconds();
            app(ReconcileRunPayments::class)->execute($school->id);
        } else {
            $llm = Mockery::mock(LlmPort::class);
            $llm->shouldNotReceive('complete');
            app()->instance(LlmPort::class, $llm);
            $this->travel(901)->seconds();
            app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        }
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->reason)->toBe('operator_needed')
            ->and($commerce->statuses)->toBe([])->and($commerce->settlements)->toBe([]);
    });
})->with([true, false]);

it('persists reserve attempts before IO and bounds direct retries even when the provider throws', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce();
    runIntentIn($school->id, function () use ($school, $commerce): void {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10000);
        $commerce->onReserve = function () use ($school, $commerce): void {
            expect(DB::transactionLevel())->toBe(0)
                ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->attempts)->toBe(count($commerce->calls));
            throw new RuntimeException('lost reserve reply');
        };
        for ($i = 0; $i < 7; $i++) {
            app(ReserveRunIntent::class)->execute($school->id, $intent->id);
        }
        expect($commerce->calls)->toBe(array_fill(0, 5, $intent->operation_id))
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->reason)->toBe('operator_needed');
    });
});

it('fences an old status reply when another reconciler owns a newer attempt', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce, $id): void {
        app(ExecuteRunExecution::class)->execute($school->id, AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->id);
        $commerce->statusAnswers = [ReservationAnswer::settled('captured', $id), ReservationAnswer::unknown('status_unavailable')];
        $reconcile = app(ReconcileRunPayments::class);
        $this->travel(61)->seconds();
        $commerce->onStatus = function () use ($reconcile, $school): void {
            $this->travel(901)->seconds();
            expect($reconcile->execute($school->id)['checked'])->toBe(1);
        };
        expect($reconcile->execute($school->id)['confirmed'])->toBe(0)
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
        $this->travel(901)->seconds();
        $commerce->statusAnswers = [ReservationAnswer::settled('captured', $id)];
        expect($reconcile->execute($school->id)['confirmed'])->toBe(1)
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeArray()
            ->and($commerce->settlements)->toHaveCount(1);
    });
});

it('bounds local finalization failures after confirmed capture without sending another payment command', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $id)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        /** @var StateMachinePort&Mockery\MockInterface $machines */
        $machines = Mockery::mock(StateMachinePort::class);
        $machines->shouldReceive('fire')->times(5)->andThrow(new RuntimeException('local projection unavailable'));
        $settle = new SettleRunExecution($commerce, $machines, app(AiTaskRunWriter::class));
        $worker = new ExecuteRunExecution(app(LlmPort::class), app(StateMachinePort::class), $settle);
        expect(fn () => $worker->execute($school->id, $execution->id))->toThrow(RuntimeException::class);
        $reconcile = new ReconcileRunPayments($commerce, $settle);
        for ($i = 1; $i < 5; $i++) {
            $this->travel(901)->seconds();
            $reconcile->execute($school->id);
        }
        $this->travel(901)->seconds();
        $reconcile->execute($school->id);
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->reason)->toBe('operator_needed')
            ->and($commerce->settlements)->toHaveCount(1)->and($commerce->statuses)->toBe([])
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
    });
});

it('compensates a task cancelled before provider dispatch even if a worker has already examined it', function (bool $workerExamined): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $commerce->statusAnswers = [ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String())];
    $commerce->settlementAnswers = [ReservationAnswer::settled('released', $id)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest(schoolId: $school->id, agentCode: AgentCode::LessonSummary->value, subjectType: 'lsn_lessons'));
    $llm = Mockery::mock(LlmPort::class);
    $llm->shouldNotReceive('complete');
    app()->instance(LlmPort::class, $llm);
    runIntentIn($school->id, function () use ($school, $handle, $workerExamined): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(CancelAgentRun::class)->execute($handle->taskId);
        if ($workerExamined) {
            app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        }
        $this->travel(61)->seconds();
        expect(app(ReconcileRunPayments::class)->execute($school->id)['confirmed'])->toBe(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('released')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe('released');
    });
})->with([true, false]);

/** One-shot loss after a real SQL statement (or its outer commit), restored even when the use-case catches it. */
function runIntentPersistenceLoss(callable $matches, callable $operation, bool $afterCommit = false): mixed
{
    $connection = DB::connection();
    $original = $connection->getEventDispatcher();
    expect($original)->not->toBeNull();
    $dispatcher = clone $original;
    $armed = false;
    $fired = false;
    $lose = function () use (&$fired): never {
        $fired = true;
        throw new RuntimeException('simulated_persistence_boundary_loss');
    };
    $dispatcher->listen(QueryExecuted::class, function ($query) use ($matches, $afterCommit, &$armed, &$fired, $lose): void {
        if (! $fired && $matches($query)) {
            if ($afterCommit) {
                $armed = true;
            } else {
                $lose();
            }
        }
    });
    $dispatcher->listen(TransactionCommitted::class, function ($event) use (&$armed, &$fired, $lose): void {
        if ($armed && ! $fired && $event->connection->transactionLevel() === 0) {
            $lose();
        }
    });
    $connection->setEventDispatcher($dispatcher);
    try {
        return $operation();
    } finally {
        $connection->setEventDispatcher($original);
        expect($fired)->toBeTrue('the requested persistence boundary must be reached');
    }
}

function runIntentStateWrite(string $table, string $state): Closure
{
    return fn ($query): bool => str_starts_with($query->sql, 'update "'.$table.'"') && in_array($state, $query->bindings, true);
}

/** Persist a known LLM reply but lose the worker before selecting a payment. */
function runIntentReadyBeforePayment(string $schoolId, string $executionId): void
{
    // Response and retirement of a lease operator marker now commit together. Lose the committed response,
    // rather than throwing inside that transaction and correctly rolling the response back.
    runIntentPersistenceLoss(runIntentStateWrite('ai_run_executions', AiRunExecution::READY), fn () => app(ExecuteRunExecution::class)->execute($schoolId, $executionId), afterCommit: true);
    expect(AiRunExecution::query()->where('ai_run_executions.school_id', $schoolId)->findOrFail($executionId)->state)->toBe(AiRunExecution::READY);
}

it('retains uncertain custody when the known-response transaction rolls back before commit', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    aiRunAgent(aiRunRequest($school->id, AgentCode::LessonSummary->value, 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        runIntentPersistenceLoss(runIntentStateWrite('ai_run_executions', AiRunExecution::READY),
            fn () => app(ExecuteRunExecution::class)->execute($school->id, $execution->id));
        $saved = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->sole();
        expect($saved->state)->toBe(AiRunExecution::UNCERTAIN)->and($saved->result)->toBeNull()->and($commerce->settlements)->toBe([]);
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        expect($commerce->settlements)->toBe([]);
    });
});

it('recovers a lost reserve persistence transaction with the same operation and bounded attempt', function (): void {
    $id = (string) Str::uuid7();
    $answer = ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String());
    $commerce = runIntentCommerce($answer, $answer);
    $school = aiLifecycleSchool();
    runIntentIn($school->id, function () use ($school, $commerce, $id): void {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10000);
        expect(fn () => runIntentPersistenceLoss(
            runIntentStateWrite('ai_run_intents', AiRunIntent::RESERVED),
            fn () => app(ReserveRunIntent::class)->execute($school->id, $intent->id),
        ))->toThrow(RuntimeException::class, 'simulated_persistence_boundary_loss');
        $before = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->findOrFail($intent->id);
        expect($before->state)->toBe(AiRunIntent::PENDING)->and($before->attempts)->toBe(1)->and($before->reservation_id)->toBeNull();
        $after = (new ReserveRunIntent($commerce))->execute($school->id, $intent->id);
        expect($after->state)->toBe(AiRunIntent::RESERVED)->and($after->reservation_id)->toBe($id)
            ->and($after->attempts)->toBe(2)->and($commerce->calls)->toBe([$intent->operation_id, $intent->operation_id]);
    });
});

it('rolls back an inbox insert loss with its task and compensates the committed orphan reservation', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    expect(fn () => runIntentPersistenceLoss(
        fn ($query): bool => str_starts_with($query->sql, 'insert into "ai_run_executions"'),
        fn () => aiRunAgent(aiRunRequest($school->id, AgentCode::LessonSummary->value, 'lsn_lessons')),
    ))->toThrow(RuntimeException::class, 'simulated_persistence_boundary_loss');
    runIntentIn($school->id, function () use ($school, $commerce, $id): void {
        expect(AiTask::query()->where('ai_tasks.school_id', $school->id)->count())->toBe(0)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->task_id)->toBeNull();
        $commerce->statusAnswers = [ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String())];
        $commerce->settlementAnswers = [ReservationAnswer::settled('released', $id)];
        $this->travel(61)->seconds();
        expect(app(ReconcileRunPayments::class)->execute($school->id)['compensated'])->toBe(1)
            ->and($commerce->calls)->toHaveCount(1)->and($commerce->settlements)->toHaveCount(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('released');
    });
});

it('never replays a provider after losing the committed dispatch claim', function (): void {
    runIntentStart(ReservationAnswer::reserved((string) Str::uuid7(), now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    aiRunAgent(aiRunRequest($school->id, AgentCode::LessonSummary->value, 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        expect(fn () => runIntentPersistenceLoss(runIntentStateWrite('ai_run_executions', AiRunExecution::RUNNING),
            fn () => app(ExecuteRunExecution::class)->execute($school->id, $execution->id), afterCommit: true,
        ))->toThrow(RuntimeException::class, 'simulated_persistence_boundary_loss');
        $this->travel(MaintainRunLeases::MAX_RUNNING_SECONDS + 1)->seconds();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $report = app(ReconcileRunPayments::class)->execute($school->id);
        expect($report['operator_needed'])->toBe(1)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe(AiRunExecution::UNCERTAIN)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->reason)->toBe('operator_needed');
    });
});

it('resumes a committed private provider reply without a second LLM request', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $id)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest($school->id, AgentCode::LessonSummary->value, 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        /** @var LlmPort&Mockery\MockInterface $llm */
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andReturn(new LlmResult('{"preview":"once"}', 'single-provider', 2, 3, 4));
        app()->instance(LlmPort::class, $llm);
        runIntentReadyBeforePayment($school->id, $execution->id);
        expect($commerce->settlements)->toBe([])->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
        (new ExecuteRunExecution($llm, app(StateMachinePort::class), app(SettleRunExecution::class)))->execute($school->id, $execution->id);
        expect($commerce->settlements)->toHaveCount(1)->and(app(AgentTaskReader::class)->output($handle->taskId))->toBe(['preview' => 'once'])
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->tokens_out)->toBe(3);
    });
});

it('recovers payment selection or owner-confirmation persistence loss by status with a stable key', function (string $action, bool $afterOwner): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $terminal = $action === 'capture' ? 'captured' : 'released';
    $commerce->settlementAnswers = [ReservationAnswer::settled($terminal, $id)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest($school->id, AgentCode::LessonSummary->value, 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce, $id, $action, $terminal, $afterOwner): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        if ($action === 'capture') {
            runIntentReadyBeforePayment($school->id, $execution->id);
        }
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $match = $afterOwner ? runIntentStateWrite('ai_run_intents', $terminal)
            : fn ($query): bool => str_starts_with($query->sql, 'update "ai_run_intents"') && str_contains($query->sql, '"settlement_operation_id"');
        expect(fn () => runIntentPersistenceLoss($match,
            fn () => app(SettleRunExecution::class)->execute($school->id, $execution->id, $action), afterCommit: ! $afterOwner,
        ))->toThrow(RuntimeException::class, 'simulated_persistence_boundary_loss');
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        $operation = $intent->settlement_operation_id;
        expect($operation)->not->toBeNull()->and($intent->settlement_outcome)->toBe('pending')
            ->and($commerce->settlements)->toHaveCount($afterOwner ? 1 : 0)
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull();
        $commerce->statusAnswers = [$afterOwner ? ReservationAnswer::settled($terminal, $id) : ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String())];
        $this->travel(61)->seconds();
        expect(app(ReconcileRunPayments::class)->execute($school->id)['confirmed'])->toBe(1);
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $after = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($commerce->settlements)->toHaveCount(1)->and($commerce->settlements[0][1])->toBe($operation)
            ->and($after->settlement_operation_id)->toBe($operation)->and($after->state)->toBe($terminal)
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe($action === 'capture' ? 'completed' : 'cancelled');
    });
})->with([['capture', false], ['capture', true], ['release', false], ['release', true]]);

it('rolls back output metering task completion and inbox finalization together on publication loss', function (): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $id)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest($school->id, AgentCode::LessonSummary->value, 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        expect(fn () => runIntentPersistenceLoss(runIntentStateWrite('ai_run_executions', AiRunExecution::PUBLISHED),
            fn () => app(ExecuteRunExecution::class)->execute($school->id, $execution->id),
        ))->toThrow(RuntimeException::class, 'simulated_persistence_boundary_loss');
        $task = AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId);
        expect($task->status->value)->toBe('running')->and($task->tokens_out)->toBeNull()
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull()
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('captured')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe(AiRunExecution::READY);
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $this->travel(61)->seconds();
        app(ReconcileRunPayments::class)->execute($school->id);
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        expect($commerce->settlements)->toHaveCount(1)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe(AiRunExecution::PUBLISHED)
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeArray();
    });
});

it('does not schedule local retries after losing the acknowledgment of a successful final commit', function (string $action): void {
    $id = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($id, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled($action === 'capture' ? 'captured' : 'released', $id)];
    $school = aiLifecycleSchool();
    $handle = aiRunAgent(aiRunRequest($school->id, AgentCode::LessonSummary->value, 'lsn_lessons'));
    runIntentIn($school->id, function () use ($school, $handle, $commerce, $action): void {
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        $terminal = $action === 'capture' ? AiRunExecution::PUBLISHED : AiRunExecution::RELEASED;
        $operation = $action === 'capture'
            ? fn () => app(ExecuteRunExecution::class)->execute($school->id, $execution->id)
            : fn () => app(SettleRunExecution::class)->execute($school->id, $execution->id, 'release');
        expect(fn () => runIntentPersistenceLoss(runIntentStateWrite('ai_run_executions', $terminal), $operation, afterCommit: true))
            ->toThrow(RuntimeException::class, 'simulated_persistence_boundary_loss');
        expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe($terminal)
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe($action === 'capture' ? 'completed' : 'cancelled');
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $this->travel(61)->seconds();
        app(ReconcileRunPayments::class)->execute($school->id);
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($intent->reconcile_enabled)->toBeFalse()->and($intent->reconcile_error)->toBeNull()
            ->and($commerce->settlements)->toHaveCount(1)->and($commerce->statuses)->toBe([]);
        expect($intent->reconcile_attempts)->toBe(0);
        // Reconcile a marker persisted by an older worker with the post-commit acknowledgment bug.
        AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($intent->id)->update([
            'reconcile_enabled' => true, 'reconcile_error' => 'local_finalization_failed',
            'reconcile_attempts' => 1, 'reconcile_after' => now(),
        ]);
        app(ReconcileRunPayments::class)->execute($school->id);
        $recovered = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($recovered->reconcile_enabled)->toBeFalse()->and($recovered->reconcile_error)->toBeNull()
            ->and($recovered->reconcile_attempts)->toBe(1)->and($commerce->settlements)->toHaveCount(1)
            ->and($commerce->statuses)->toBe([]);
    });
})->with(['capture', 'release']);

it('reuses one native operation before and after task completion without another reservation', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $reservation)];
    $school = aiLifecycleSchool();
    $operation = (string) Str::uuid7();
    $request = new AgentRunRequest(agentCode: 'lesson_summary', schoolId: $school->id, input: ['prompt' => 'durable operation'], operationId: $operation);
    runIntentIn($school->id, function () use ($school, $request, $operation, $commerce): void {
        $runner = app(AgentRunner::class);
        $first = $runner->run($request);
        expect($runner->run($request)->taskId)->toBe($first->taskId);
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        $replay = $runner->run($request);
        $task = AiTask::query()->findOrFail($first->taskId);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($task->status)->toBe(AiTaskStatus::Completed)->and($replay->taskId)->toBe($first->taskId)->and($replay->reused)->toBeTrue()
            ->and($task->operation_id)->toBe($operation)->and($task->request_hash)->toBe($request->requestHash())
            ->and($intent->operation_id)->toBe($operation)->and($intent->data_ref)->toBe($request->requestHash())
            ->and($commerce->calls)->toBe([$operation])->and($commerce->settlements)->toHaveCount(1)
            ->and(AiTask::query()->count())->toBe(1)->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->count())->toBe(1);
    });
});

it('retains the same operation and intent through an unknown reserve then successful admission retry', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::unknown('lost_reserve'), ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $operation = (string) Str::uuid7();
    $request = new AgentRunRequest(agentCode: 'lesson_summary', schoolId: $school->id, input: ['prompt' => 'same after timeout'], operationId: $operation);
    runIntentIn($school->id, function () use ($school, $request, $operation, $commerce): void {
        expect(fn () => app(AgentRunner::class)->run($request))->toThrow(ValidationException::class);
        expect(AiTask::query()->count())->toBe(0);
        $first = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        $handle = app(AgentRunner::class)->run($request);
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->id)->toBe($first->id)
            ->and($commerce->calls)->toBe([$operation, $operation])
            ->and(AiTask::query()->findOrFail($handle->taskId)->operation_id)->toBe($operation);
    });
});

it('recovers an admission commit acknowledgment loss by finding its already committed task and execution', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $operation = (string) Str::uuid7();
    $request = new AgentRunRequest(agentCode: 'lesson_summary', schoolId: $school->id, input: ['prompt' => 'lost caller acknowledgment'], operationId: $operation);
    runIntentIn($school->id, function () use ($school, $request, $operation, $commerce): void {
        expect(fn () => runIntentPersistenceLoss(
            fn ($query): bool => str_starts_with($query->sql, 'insert into "ai_run_executions"'),
            fn () => app(AgentRunner::class)->run($request), afterCommit: true,
        ))->toThrow(RuntimeException::class, 'simulated_persistence_boundary_loss');
        $task = AiTask::query()->where('operation_id', $operation)->sole();
        $recovered = app(AgentRunner::class)->run($request);
        expect($recovered->taskId)->toBe($task->id)->and($recovered->reused)->toBeTrue()->and($commerce->calls)->toBe([$operation])
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->count())->toBe(1);
    });
});

it('refuses a different immutable native operation body without reserving again', function (string $field): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $operation = (string) Str::uuid7();
    $request = new AgentRunRequest(agentCode: 'lesson_summary', schoolId: $school->id, input: ['prompt' => 'original'], operationId: $operation);
    runIntentIn($school->id, function () use ($school, $request, $operation, $commerce, $field): void {
        app(AgentRunner::class)->run($request);
        $changed = new AgentRunRequest(agentCode: 'lesson_summary', schoolId: $school->id,
            input: ['prompt' => $field === 'input' ? 'changed' : 'original'],
            initiatedBy: $field === 'actor' ? (string) Str::uuid7() : null, operationId: $operation);
        expect(fn () => app(AgentRunner::class)->run($changed))->toThrow(ValidationException::class)
            ->and($commerce->calls)->toBe([$operation])->and(AiTask::query()->count())->toBe(1);
    });
})->with(['input', 'actor']);

it('replays a free terminal operation without creating a second task or a paid intent', function (): void {
    $commerce = runIntentStart();
    AiAgent::query()->where('code', AgentCode::LessonSummary->value)->update(['credit_price' => '0.0000']);
    $school = aiLifecycleSchool();
    $request = new AgentRunRequest(agentCode: 'lesson_summary', schoolId: $school->id, input: ['prompt' => 'free durable operation'], estimate: '0', operationId: (string) Str::uuid7());
    runIntentIn($school->id, function () use ($school, $request, $commerce): void {
        $first = app(AgentRunner::class)->run($request);
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        expect(app(AgentRunner::class)->run($request)->taskId)->toBe($first->taskId)
            ->and(AiTask::query()->findOrFail($first->taskId)->status)->toBe(AiTaskStatus::Completed)
            ->and(AiTask::query()->count())->toBe(1)->and($commerce->calls)->toBe([])
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(0);
    });
});

it('refuses malformed operation ids and caller transactions before any owner entitlement IO', function (): void {
    runIntentStart();
    $school = aiLifecycleSchool();
    $entitlements = Mockery::mock(EntitlementPort::class);
    $entitlements->shouldNotReceive('isAgentEnabled');
    app()->instance(EntitlementPort::class, $entitlements);
    runIntentIn($school->id, function () use ($school): void {
        expect(fn () => app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, [], operationId: 'invalid')))->toThrow(ValidationException::class)
            ->and(fn () => DB::transaction(fn () => app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, [], operationId: (string) Str::uuid7()))))->toThrow(LogicException::class, 'outside a local transaction');
    });
});

it('hashes map order canonically while preserving list order and scalar types in durable requests', function (): void {
    $school = (string) Str::uuid7();
    $hash = fn (array $input): string => (new AgentRunRequest('tutor', $school, $input, operationId: (string) Str::uuid7()))->requestHash();
    expect($hash(['b' => ['z' => 1, 'a' => 2], 'a' => 3]))->toBe($hash(['a' => 3, 'b' => ['a' => 2, 'z' => 1]]))
        ->and($hash([1, 2]))->not->toBe($hash([2, 1]))->and($hash([1]))->not->toBe($hash([1.0]));
});

it('converges two interleaved native admissions on one task intent and execution', function (): void {
    $reservation = (string) Str::uuid7();
    $answer = ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String());
    $commerce = runIntentStart($answer, $answer);
    $school = aiLifecycleSchool();
    $operation = (string) Str::uuid7();
    $request = new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'interleaved admission'], operationId: $operation);
    runIntentIn($school->id, function () use ($school, $commerce, $request, $operation): void {
        $nested = null;
        $commerce->onReserve = function () use ($commerce, $request, &$nested): void {
            expect(DB::transactionLevel())->toBe(0);
            $commerce->onReserve = null;
            $nested = app(AgentRunner::class)->run($request);
        };
        $outer = app(AgentRunner::class)->run($request);
        expect($nested)->not->toBeNull()->and($outer->taskId)->toBe($nested->taskId)->and($outer->reused)->toBeTrue()
            ->and($commerce->calls)->toBe([$operation, $operation])->and(AiTask::query()->count())->toBe(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->count())->toBe(1)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->count())->toBe(1);
    });
});

it('refuses a changed operation body while the original reserve remains uncertain', function (string $field): void {
    $commerce = runIntentStart(ReservationAnswer::unknown('lost_reserve'));
    $school = aiLifecycleSchool();
    $operation = (string) Str::uuid7();
    $request = new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'first body'], operationId: $operation);
    runIntentIn($school->id, function () use ($school, $request, $commerce, $operation, $field): void {
        expect(fn () => app(AgentRunner::class)->run($request))->toThrow(ValidationException::class);
        $changed = new AgentRunRequest('lesson_summary', $school->id, ['prompt' => $field === 'input' ? 'different body' : 'first body'],
            estimate: $field === 'estimate' ? '0' : null, operationId: $operation);
        expect(fn () => app(AgentRunner::class)->run($changed))->toThrow(LogicException::class, 'different admission body')
            ->and($commerce->calls)->toBe([$operation])->and(AiTask::query()->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->data_ref)->toBe($request->requestHash());
    });
})->with(['input', 'estimate']);

it('does not let an unkeyed caller adopt an active task with a durable operation identity', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $subject = (string) Str::uuid7();
    $operation = (string) Str::uuid7();
    runIntentIn($school->id, function () use ($school, $subject, $operation, $commerce): void {
        app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'identified'],
            subjectType: 'lsn_lessons', subjectId: $subject, operationId: $operation));
        expect(fn () => app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'adopted'],
            subjectType: 'lsn_lessons', subjectId: $subject)))->toThrow(ValidationException::class)
            ->and($commerce->calls)->toBe([$operation])->and(AiTask::query()->count())->toBe(1);
    });
});

it('checks personal settlement owner facts before local SQL locks', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $reservation)];
    $school = aiLifecycleSchool();
    $student = UserRef::create()->id;
    $actor = UserRef::create()->id;
    $world = InteractiveWorld::bind();
    $world->consent($actor, $student, $school->id, 'personal_data');
    $transactions = [];
    $consents = Mockery::mock(ConsentService::class);
    $consents->shouldReceive('current')->andReturnUsing(function (...$arguments) use ($world, &$transactions) {
        $transactions[] = DB::transactionLevel();
        expect(DB::transactionLevel())->toBe(0);

        return $world->current(...$arguments);
    });
    $consents->shouldReceive('isGranted')->andReturnUsing(function (...$arguments) use ($world, &$transactions): bool {
        $transactions[] = DB::transactionLevel();
        expect(DB::transactionLevel())->toBe(0);

        return $world->isGranted(...$arguments);
    });
    app()->instance(ConsentService::class, $consents);
    $erasure = Mockery::mock(ErasureReviewSource::class);
    $erasure->shouldReceive('requests')->andReturnUsing(function () use (&$transactions): array {
        $transactions[] = DB::transactionLevel();
        expect(DB::transactionLevel())->toBe(0);

        return [];
    });
    app()->instance(ErasureReviewSource::class, $erasure);
    runIntentIn($school->id, function () use ($school, $student, $actor, $commerce, &$transactions): void {
        $handle = app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'personal result'],
            studentId: $student, initiatedBy: $actor));
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
        expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->whereKey($execution->id)->sole()->state)->toBe(AiRunExecution::PUBLISHED)
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeArray()
            ->and(array_unique($transactions))->toBe([0])->and($commerce->settlements)->toHaveCount(1);
    });
});

it('retains confirmed personal capture through revoked local finalization and recovers without a second capture', function (): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $commerce->settlementAnswers = [ReservationAnswer::settled('captured', $reservation)];
    $school = aiLifecycleSchool();
    $student = UserRef::create()->id;
    $actor = UserRef::create()->id;
    $world = InteractiveWorld::bind();
    ErasureRequests::bind();
    $world->consent($actor, $student, $school->id, 'personal_data');
    $llm = Mockery::mock(LlmPort::class);
    $llm->shouldReceive('complete')->once()->andReturnUsing(function () use ($world, $actor, $student, $school): LlmResult {
        expect(DB::transactionLevel())->toBe(0);
        $world->consent($actor, $student, $school->id, 'ai_behavior_analysis', false);

        return new LlmResult('{"preview":"private"}', 'test-model', 1, 1, 1);
    });
    app()->instance(LlmPort::class, $llm);
    runIntentIn($school->id, function () use ($school, $student, $actor, $world, $commerce): void {
        $handle = app(AgentRunner::class)->run(new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'revoke during execution'],
            studentId: $student, initiatedBy: $actor));
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        expect(fn () => app(ExecuteRunExecution::class)->execute($school->id, $execution->id))->toThrow(ValidationException::class);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($intent->state)->toBe('captured')->and($intent->settlement_outcome)->toBe('confirmed')
            ->and($intent->reconcile_error)->toBe('local_finalization_failed')->and($intent->reconcile_attempts)->toBe(1)
            ->and(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Running)
            ->and(DB::table('ai_task_payloads')->where('ai_task_id', $handle->taskId)->value('output'))->toBeNull()
            ->and($commerce->settlements)->toHaveCount(1);
        $world->consent($actor, $student, $school->id, 'ai_behavior_analysis', true);
        $this->travel(61)->seconds();
        app(ReconcileRunPayments::class)->execute($school->id);
        expect(app(AgentTaskReader::class)->output($handle->taskId))->toBe(['preview' => 'private'])
            ->and(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Completed)
            ->and($commerce->settlements)->toHaveCount(1)->and($commerce->statuses)->toBe([]);
    });
});

it('binds admission consent and input and rechecks current data permission before the first provider dispatch', function (string $change): void {
    $reservation = (string) Str::uuid7();
    $commerce = runIntentStart(ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String()));
    $school = aiLifecycleSchool();
    $world = InteractiveWorld::bind();
    $erasures = ErasureRequests::bind();
    $student = UserRef::create()->id;
    $actor = UserRef::create()->id;
    $consent = $world->consent($actor, $student, $school->id, 'personal_data');
    $request = new AgentRunRequest('lesson_summary', $school->id, ['prompt' => 'protected queued prompt'], studentId: $student, initiatedBy: $actor);
    runIntentIn($school->id, function () use ($school, $world, $erasures, $student, $actor, $consent, $request, $change, $commerce): void {
        $handle = app(AgentRunner::class)->run($request);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole();
        expect($intent->consent_ref)->toStartWith('personal_data:'.$consent->id.':')
            ->and($intent->data_ref)->toBe($request->requestHash());
        match ($change) {
            'revoke' => $world->consent($actor, $student, $school->id, 'personal_data', false),
            'erasure' => $erasures->request($student),
            'grant' => app(CommerceEntitlements::class)->disable($school->id, 'lesson_summary'),
            'identity_down' => app()->instance(ConsentService::class, new class implements ConsentService
            {
                public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
                {
                    throw new CapabilityUnavailable('consent', 'identity', 'unavailable');
                }

                public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
                {
                    throw new LogicException('unexpected');
                }

                public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
                {
                    throw new LogicException('unexpected');
                }
            }),
            default => throw new InvalidArgumentException('Unknown consent change.'),
        };
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $execution = AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole();
        try {
            app(ExecuteRunExecution::class)->execute($school->id, $execution->id);
            test()->fail('Forbidden prompt was sent.');
        } catch (ValidationException|CapabilityUnavailable) {
            expect(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe(AiRunExecution::QUEUED)
                ->and(AiTask::query()->findOrFail($handle->taskId)->status)->toBe(AiTaskStatus::Queued)
                ->and($commerce->settlements)->toBe([])->and($commerce->calls)->toHaveCount(1);
        }
    });
})->with(['revoke', 'erasure', 'grant', 'identity_down']);
