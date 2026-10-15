<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Application\Run\CancelAgentRun;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Run\ReconcileRunIntents;
use AiCore\Application\Run\RecordRunIntent;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Application\Run\RunIntentGate;
use AiCore\Application\Run\SettleRunExecution;
use AiCore\Application\Run\StartAgentRun;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// A run-owned database is discarded by tools/bin/test. These scenarios need real commits before provider IO.
trait CommittedRunIntentDatabase
{
    use RefreshDatabase;

    protected function connectionsToTransact(): array
    {
        return [];
    }
}

uses(ServiceTestCase::class, CommittedRunIntentDatabase::class)->group('AiRunIntent');

/** Commerce double at the port: answers in order and records every operation id it was asked with. */
function runIntentCommerce(ReservationAnswer ...$answers): object
{
    $double = new class($answers) implements CommerceReservations
    {
        /** @var list<string> */
        public array $calls = [];

        public array $settlements = [];

        public array $settlementAnswers = [];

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

        /** @param list<ReservationAnswer> $answers */
        public function __construct(private array $answers) {}

        public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
        {
            $this->calls[] = $operationId;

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

it('commits the intent before commerce is asked, with a fresh operation id and pending state', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce();

    $intent = runIntentIn($school->id, fn (): AiRunIntent => app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000, consentRef: 'consent:1', dataRef: 'data:1'));

    expect($intent->state)->toBe(AiRunIntent::PENDING)
        ->and($intent->operation_id)->toBeString()->not->toBe('')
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
            ->and($intent->state)->toBe('reserved')
            ->and($commerce->settlements)->toHaveCount(1)
            ->and(app(AgentTaskReader::class)->output($handle->taskId))->toBeNull()
            ->and(app(AgentTaskReader::class)->isAttested($handle->taskId))->toBeFalse();
        expect(fn () => app(SettleRunExecution::class)->execute($school->id, $execution->id, 'release'))->toThrow(LogicException::class);
        expect(fn () => app(CancelAgentRun::class)->execute($handle->taskId))->toThrow(LogicException::class);
        expect(fn () => app(AiTaskRunWriter::class)->writeOutput($handle->taskId, ['preview' => 'unpaid']))->toThrow(LogicException::class);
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
        $badMachines = Mockery::mock(StateMachinePort::class);
        $badMachines->shouldReceive('fire')->once()->andThrow(new RuntimeException('crash before local cancellation'));
        $settle = new SettleRunExecution($commerce, $badMachines, app(AiTaskRunWriter::class));
        expect(fn () => $settle->execute($school->id, $execution->id, 'release'))->toThrow(RuntimeException::class);
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->sole()->state)->toBe('released');
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $this->artisan('ai:runs:work', ['schoolId' => $school->id])->assertExitCode(0);
        expect($commerce->settlements)->toHaveCount(1)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $school->id)->sole()->state)->toBe('released')
            ->and(AiTask::query()->where('ai_tasks.school_id', $school->id)->findOrFail($handle->taskId)->status->value)->toBe('cancelled');
    });
});
