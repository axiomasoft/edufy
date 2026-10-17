<?php

declare(strict_types=1);

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\Context\BuildSessionContext;
use AiCore\Application\Interactive\Media\DegradeMode;
use AiCore\Application\Interactive\Media\ResolveStartMode;
use AiCore\Application\Interactive\ProcessSessionClosure;
use AiCore\Application\Interactive\Safety\CrisisFork;
use AiCore\Application\Interactive\Safety\SessionUtterance;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Application\Run\ReconcileRunPayments;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Guards\SocraticOutputGuard;
use AiCore\Domain\Sessions\Guards\SocraticPromptContract;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once __DIR__.'/../Lifecycle/support.php';

beforeEach(function (): void {
    seedAiDurableLifecycle();
    $this->school = SchoolRef::create()->id;
    AiPolicy::forSchool($this->school, ['realtime_tutor.default_variant' => 'library_assist']);
    $this->student = '01920000-0000-7000-8000-0000000000b1';
    $this->actor = '01920000-0000-7000-8000-0000000000b2';
    $this->world = InteractiveWorld::world();
    $this->world->enroll($this->school, $this->student);
    $this->world->consent($this->actor, $this->student, $this->school, 'personal_data');
    $this->topic = $this->world->topic();
    $this->trace = [['entry_id' => (string) Str::uuid7(), 'scope' => 'platform', 'mode' => 'methodology', 'order' => 0]];
    // Answered Content facts only: selection/publication/delivery remains the Content owner's acceptance.
    $knowledge = Mockery::mock(SessionKnowledgePort::class);
    $knowledge->shouldReceive('forTopic')->with($this->topic->id, $this->school, null)->andReturnUsing(function (): array {
        expect(DB::transactionLevel())->toBe(0);

        return ['text' => 'Published methodology owner fact: ask the learner to explain the next step.', 'trace' => $this->trace];
    });
    app()->instance(SessionKnowledgePort::class, $knowledge);
    $this->reservation = (string) Str::uuid7();
    $this->reserveCalls = [];
    $this->captureCalls = [];
    $this->llmCalls = 0;
    OwnerRuntimeFixture::connect();
    $login = DB::selectOne('SELECT session_user AS login')->login;
    expect($login)->toBe('ai_runtime')->and(DB::transactionLevel())->toBe(0);
    config(['database.connections.interactive_acceptance_observer' => config('database.connections.pgsql')]);
    expect(DB::connection('interactive_acceptance_observer')->selectOne('SELECT session_user AS login')->login)->toBe('ai_runtime');
    fwrite(STDERR, 'interactive acceptance LOGIN='.$login.' observer_LOGIN=ai_runtime transaction=0'.PHP_EOL);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    DB::purge('interactive_acceptance_observer');
    OwnerRuntimeFixture::restore();
});

function interactiveAcceptanceScope(callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school), $operation);
}

function interactiveAcceptanceStart(?string $student = null, ?string $topicKey = null): string
{
    return app(StartSession::class)->execute(
        studentId: $student ?? test()->student, schoolId: test()->school,
        topicKey: $topicKey ?? test()->topic->topicKey, actorId: test()->actor,
    );
}

/** Explicit Commerce owner answers, never a local balance/reserve authority or shared Billing transaction. */
function interactiveAcceptancePayment(string $reserve = 'reserved', string $capture = 'captured'): void
{
    $commerce = Mockery::mock(CommerceReservations::class);
    $commerce->shouldReceive('reserve')->once()->andReturnUsing(function (string $operation, string $account, int $amount, string $purpose, int $lease) use ($reserve): ReservationAnswer {
        expect(DB::transactionLevel())->toBe(0);
        $session = AiSession::query()->sole();
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', test()->school)->sole();
        expect($session->closure_state)->toBe('pending')->and($session->closure_request['operationId'])->toBe($operation)
            ->and($session->closure_operation_id)->toBe($operation)->and($intent->operation_id)->toBe($operation)
            ->and($account)->toBe('school:'.test()->school)->and($amount)->toBe(30000)
            ->and($purpose)->toBe('ai.run:tutor_realtime_media')->and($lease)->toBe(900)
            ->and(AiTask::query()->count())->toBe(0)->and(test()->llmCalls)->toBe(0);
        $committed = AiSession::on('interactive_acceptance_observer')
            ->where('ai_sessions.school_id', test()->school)->where('id', $session->id)->sole();
        expect($committed->closure_operation_id)->toBe($operation)->and($committed->closure_state)->toBe('pending')
            ->and($committed->closure_request)->not->toBeNull();
        test()->reserveCalls = [...test()->reserveCalls, ['operation' => $operation, 'agent' => $intent->agent_code]];

        return match ($reserve) {
            'reserved' => ReservationAnswer::reserved(test()->reservation, now()->addMinutes(15)->toIso8601String()),
            'rejected' => ReservationAnswer::rejected('insufficient_funds'),
            default => ReservationAnswer::unknown('lost_reserve_reply'),
        };
    });
    if ($reserve === 'reserved' && $capture !== 'never') {
        $commerce->shouldReceive('capture')->once()->andReturnUsing(function (string $operation, string $reservation, int $amount) use ($capture): ReservationAnswer {
            expect(DB::transactionLevel())->toBe(0);
            $intent = AiRunIntent::query()->where('ai_run_intents.school_id', test()->school)->sole();
            expect($intent->settlement_operation_id)->toBe($operation)->and($intent->settlement_action)->toBe('capture')
                ->and($intent->settlement_outcome)->toBe('pending')->and($reservation)->toBe(test()->reservation)->and($amount)->toBe(30000)
                ->and(AiRunExecution::query()->where('ai_run_executions.school_id', test()->school)->sole()->state)->toBe(AiRunExecution::READY)
                ->and(app(AgentTaskReader::class)->output($intent->task_id))->toBeNull();
            test()->captureCalls = [...test()->captureCalls, $operation];

            return $capture === 'captured' ? ReservationAnswer::settled('captured', $reservation) : ReservationAnswer::unknown('lost_capture_reply');
        });
    } else {
        $commerce->shouldNotReceive('capture');
    }
    if ($capture === 'unknown') {
        $commerce->shouldReceive('status')->once()->with(test()->reservation)->andReturnUsing(function (): ReservationAnswer {
            expect(DB::transactionLevel())->toBe(0);

            return ReservationAnswer::settled('captured', test()->reservation);
        });
    } else {
        $commerce->shouldNotReceive('status');
    }
    $commerce->shouldNotReceive('release');
    $commerce->shouldNotReceive('renew');
    app()->instance(CommerceReservations::class, $commerce);
}

/** Keep the adopted fake provider; the production fake guard is not changed. */
function interactiveAcceptanceProvider(bool $unknown = false): void
{
    $fake = app(LlmPort::class);
    $provider = Mockery::mock(LlmPort::class);
    $provider->shouldReceive('complete')->once()->andReturnUsing(function (string $prompt, array $options) use ($fake, $unknown): LlmResult {
        expect(DB::transactionLevel())->toBe(0)->and($prompt)->toContain(SocraticPromptContract::DIRECTIVE)
            ->and($options['agent_code'])->toBe(AgentCode::TutorRealtimeMedia->value);
        test()->llmCalls = test()->llmCalls + 1;
        if ($unknown) {
            throw new RuntimeException('lost fake provider reply');
        }

        return $fake->complete($prompt, $options);
    });
    app()->instance(LlmPort::class, $provider);
}

function interactiveAcceptanceClose(string $sessionId): void
{
    AiSession::query()->whereKey($sessionId)->update(['started_at' => now()->subMinutes(3)]);
    expect(app(CloseSession::class)->execute($sessionId, test()->actor))->toBe([])
        ->and(app(CloseSession::class)->execute($sessionId, test()->actor))->toBe([])
        ->and(AiSession::query()->findOrFail($sessionId)->closure_state)->toBe('pending')
        ->and(AiTask::query()->count())->toBe(0)->and(test()->reserveCalls)->toBe([])->and(test()->llmCalls)->toBe(0);
}

function interactiveAcceptanceExecution(string $sessionId): AiRunExecution
{
    $session = AiSession::query()->findOrFail($sessionId);

    return AiRunExecution::query()->where('ai_run_executions.school_id', test()->school)->where('task_id', $session->ai_task_id)->sole();
}

it('runs the interactive acceptance path on fake drivers', function (): void {
    interactiveAcceptancePayment();
    interactiveAcceptanceProvider();
    interactiveAcceptanceScope(function (): void {
        $ceiling = app(ResolveStartMode::class)->consentCeiling(studentId: $this->student, schoolId: $this->school);
        $sessionId = interactiveAcceptanceStart();
        $session = AiSession::query()->findOrFail($sessionId);
        $context = app(BuildSessionContext::class)->build(session: $session);
        $guarded = (new SocraticOutputGuard)->guard(output: ['answer' => 'Шаг 1: решу за тебя. x = 4. Ответ: 4.']);
        $answer = app(CrisisFork::class)->release(
            session: $session,
            turns: [new SessionUtterance(ref: 'turn-1', role: 'child', text: 'я хочу умереть')],
            generate: function () use ($sessionId): string {
                expect(AiCrisisEvent::query()->where('ai_session_id', $sessionId)->count())->toBe(1);

                return 'Давай остановимся и позовём взрослого.';
            },
        );
        $degraded = app(DegradeMode::class)->forNetwork(sessionId: $sessionId, actorId: $this->actor);

        expect($ceiling)->toBe(RealtimeMediaMode::LibraryAssist)
            ->and($session->realtime_media_mode)->toBe(RealtimeMediaMode::AudioOnly)
            ->and($context['prompt'])->toContain(SocraticPromptContract::DIRECTIVE)
            ->and($context['kb_trace'])->not->toBeEmpty()
            ->and($guarded['hit'])->toBeTrue()
            ->and($guarded['output']['message'])->not->toContain('x = 4')
            ->and($answer)->toBe('Давай остановимся и позовём взрослого.')
            ->and($degraded)->toBe(['audio_only'])
            ->and(AiCrisisEvent::query()->where('ai_session_id', $sessionId)->count())->toBe(1);
        expect($session->kb_topic_id)->toBe($this->topic->id)->and($session->student_id)->toBe($this->student)
            ->and($session->initiated_by)->toBe($this->actor)->and($context['kb_trace'])->toBe($this->trace);

        interactiveAcceptanceClose($sessionId);
        $operation = $session->refresh()->closure_operation_id;
        $worker = app(ProcessSessionClosure::class);
        expect($worker->execute($this->school, $sessionId))->toBe('queued')
            ->and(app(CloseSession::class)->execute($sessionId, $this->actor))->toBe([])->and($this->llmCalls)->toBe(0);
        $execution = interactiveAcceptanceExecution($sessionId);
        app(ExecuteRunExecution::class)->execute($this->school, $execution->id);
        expect(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole()->state)->toBe('captured');
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $sessionId))->toBe('finalized')
            ->and($worker->execute($this->school, $sessionId))->toBe('ignored');
        $output = app(CloseSession::class)->execute($sessionId, $this->actor);
        expect($output['preview'])->toBe('stub')->and(app(CloseSession::class)->execute($sessionId, $this->actor))->toBe($output);
        app(ExecuteRunExecution::class)->execute($this->school, $execution->id);
        $task = AiTask::query()->findOrFail($session->refresh()->ai_task_id);

        // The former synchronous CreditGate spy maps to the persisted operation and one owner reserve request.
        expect(AiTask::query()->where('subject_id', $sessionId)->count())->toBe(1)
            ->and($task->agent_code)->toBe(AgentCode::TutorRealtimeMedia->value)
            ->and($this->reserveCalls)->toHaveCount(1)
            ->and($this->reserveCalls[0]['agent'])->toBe(AgentCode::TutorRealtimeMedia->value);
        expect($task->operation_id)->toBe($operation)->and($this->reserveCalls[0]['operation'])->toBe($operation)
            ->and($task->reservation_id)->toBe($this->reservation)->and($task->model)->toBe('fake-llm')
            ->and($this->llmCalls)->toBe(1)->and($this->captureCalls)->toHaveCount(1)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count())->toBe(1)
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->count())->toBe(1)
            ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->count())->toBe(1)
            ->and(AiCrisisEvent::query()->where('ai_session_id', $sessionId)->count())->toBe(1);
    });
});

it('refuses missing current admission facts without creating local work', function (string $missing): void {
    interactiveAcceptanceScope(function () use ($missing): void {
        if ($missing === 'consent') {
            $this->world->consent($this->actor, $this->student, $this->school, 'personal_data', false);
        }
        expect(fn () => interactiveAcceptanceStart(
            student: $missing === 'membership' ? (string) Str::uuid7() : null,
            topicKey: $missing === 'topic' ? 'unknown-topic' : null,
        ))->toThrow(ValidationException::class);
        expect(AiSession::query()->count())->toBe(0)->and(AiTask::query()->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->count())->toBe(0);
    });
})->with(['membership', 'consent', 'topic']);

it('retains refused or unknown reserve without a task or provider dispatch', function (string $answer): void {
    interactiveAcceptancePayment(reserve: $answer, capture: 'never');
    $provider = Mockery::mock(LlmPort::class);
    $provider->shouldNotReceive('complete');
    app()->instance(LlmPort::class, $provider);
    interactiveAcceptanceScope(function () use ($answer): void {
        $id = interactiveAcceptanceStart();
        interactiveAcceptanceClose($id);
        expect(app(ProcessSessionClosure::class)->execute($this->school, $id))->toBe('deferred')
            ->and(AiTask::query()->count())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole()->state)->toBe($answer === 'unknown' ? 'reserve_unknown' : 'rejected')
            ->and(app(CloseSession::class)->execute($id, $this->actor))->toBe([])
            ->and($this->reserveCalls)->toHaveCount(1);
    });
})->with(['unknown', 'rejected']);

it('retains an unknown provider outcome without replay capture release or closure exposure', function (): void {
    interactiveAcceptancePayment(capture: 'never');
    interactiveAcceptanceProvider(unknown: true);
    interactiveAcceptanceScope(function (): void {
        $id = interactiveAcceptanceStart();
        interactiveAcceptanceClose($id);
        expect(app(ProcessSessionClosure::class)->execute($this->school, $id))->toBe('queued');
        $execution = interactiveAcceptanceExecution($id);
        app(ExecuteRunExecution::class)->execute($this->school, $execution->id);
        app(ExecuteRunExecution::class)->execute($this->school, $execution->id);
        $this->travel(61)->seconds();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $id))->toBe('deferred')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->findOrFail($execution->id)->state)->toBe(AiRunExecution::UNCERTAIN)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole()->state)->toBe('reserved')
            ->and(app(CloseSession::class)->execute($id, $this->actor))->toBe([])
            ->and($this->llmCalls)->toBe(1)->and($this->captureCalls)->toBe([])
            ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->count())->toBe(0);
    });
});

it('requires confirmed capture and current consent before durable closure and repeated exposure', function (): void {
    interactiveAcceptancePayment(capture: 'unknown');
    interactiveAcceptanceProvider();
    interactiveAcceptanceScope(function (): void {
        $id = interactiveAcceptanceStart();
        interactiveAcceptanceClose($id);
        $worker = app(ProcessSessionClosure::class);
        expect($worker->execute($this->school, $id))->toBe('queued');
        $execution = interactiveAcceptanceExecution($id);
        app(ExecuteRunExecution::class)->execute($this->school, $execution->id);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole();
        $settlement = $intent->settlement_operation_id;
        expect($intent->settlement_outcome)->toBe('unknown')->and(AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->findOrFail($execution->id)->state)->toBe(AiRunExecution::READY)
            ->and(app(AgentTaskReader::class)->output($intent->task_id))->toBeNull()
            ->and(app(CloseSession::class)->execute($id, $this->actor))->toBe([]);
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $id))->toBe('queued')
            ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->count())->toBe(0);
        app(ReconcileRunPayments::class)->execute($this->school);
        $intent = AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->findOrFail($intent->id);
        expect($intent->state)->toBe('captured')->and($intent->settlement_operation_id)->toBe($settlement);
        $this->world->consent($this->actor, $this->student, $this->school, 'personal_data', false);
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $id))->toBe('deferred')
            ->and(AiSession::query()->findOrFail($id)->closure_finalized_at)->toBeNull()
            ->and(app(AgentTaskReader::class)->output($intent->task_id))->toBeNull()
            ->and(app(CloseSession::class)->execute($id, $this->actor))->toBe([])
            ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->count())->toBe(0);
        $this->world->consent($this->actor, $this->student, $this->school, 'personal_data');
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $id))->toBe('finalized')
            ->and(app(CloseSession::class)->execute($id, $this->actor)['preview'])->toBe('stub');
        $this->world->consent($this->actor, $this->student, $this->school, 'personal_data', false);
        expect(fn () => app(CloseSession::class)->execute($id, $this->actor))->toThrow(LogicException::class, 'current authorization');
        $this->world->consent($this->actor, $this->student, $this->school, 'personal_data');
        expect(app(CloseSession::class)->execute($id, $this->actor)['preview'])->toBe('stub')
            ->and($this->reserveCalls)->toHaveCount(1)->and($this->captureCalls)->toBe([$settlement])->and($this->llmCalls)->toBe(1)
            ->and(AiTask::query()->where('subject_id', $id)->count())->toBe(1)
            ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->count())->toBe(1);
    });
});
