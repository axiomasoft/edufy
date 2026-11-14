<?php

declare(strict_types=1);

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\ProcessSessionClosure;
use AiCore\Application\Interactive\Safety\OutputSafetyFilter;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\ExecuteRunExecution;
use AiCore\Contracts\AgentRunHandle;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiRunExecution;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\KnowledgeMapEntry;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\LocalAuditRow;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once __DIR__.'/../Lifecycle/support.php';

beforeEach(function (): void {
    seedAiDurableLifecycle();
    $this->school = SchoolRef::create()->id;
    $this->student = UserRef::create()->id;
    $this->actor = UserRef::create()->id;
    InteractiveWorld::world()->consent($this->actor, $this->student, $this->school, 'personal_data');
});

afterEach(fn () => app(TenantContext::class)->clear());

function closureWorkerScope(callable $callback): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', test()->school), $callback);
}

function workerClosure(array $attributes = []): AiSession
{
    $session = AiSession::query()->create($attributes + ['student_id' => test()->student, 'school_id' => test()->school,
        'initiated_by' => test()->actor, 'status' => 'active', 'started_at' => now()->subMinutes(3),
        'tasks_total' => 4, 'tasks_completed' => 3, 'discipline_id' => (string) Str::uuid7()]);
    expect(app(CloseSession::class)->execute($session->id, test()->actor))->toBe([]);

    return $session->refresh();
}

function workerExecute(AiSession $session): void
{
    $execution = AiRunExecution::query()->where('ai_run_executions.school_id', test()->school)->where('task_id', $session->refresh()->ai_task_id)->sole();
    app(ExecuteRunExecution::class)->execute(test()->school, $execution->id);
}

function closureEvents(): int
{
    return DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->count();
}

it('completes the native queued execution before committing profile and close effects exactly once', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        $worker = app(ProcessSessionClosure::class);
        expect($worker->execute($this->school, $session->id))->toBe('queued')
            ->and(KnowledgeMapEntry::query()->count())->toBe(0)->and(closureEvents())->toBe(0);
        $session->refresh();
        $operation = $session->closure_operation_id;
        expect($session->closure_request['operationId'])->toBe($operation)->and($session->ai_task_id)->not->toBeNull()
            ->and(app(CloseSession::class)->execute($session->id, $this->actor))->toBe([]);
        workerExecute($session);
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $session->id))->toBe('finalized')
            ->and($worker->execute($this->school, $session->id))->toBe('ignored')
            ->and(app(CloseSession::class)->execute($session->id, $this->actor)['preview'])->toBe('stub')
            ->and(KnowledgeMapEntry::query()->sole()->sessions_count)->toBe(1)
            ->and(KnowledgeMapEntry::query()->sole()->mastery)->toBe(0.75)
            ->and(closureEvents())->toBe(1)->and(AiTask::query()->where('subject_id', $session->id)->count())->toBe(1);
        InteractiveWorld::world()->consent($this->actor, $this->student, $this->school, 'personal_data', false);
        expect(fn () => app(CloseSession::class)->execute($session->id, $this->actor))->toThrow(LogicException::class, 'current authorization');
    });
});

function paidClosureFacts(AiSession $session, bool $willCapture = true): void
{
    $reservation = (string) Str::uuid7();
    $commerce = Mockery::mock(CommerceReservations::class);
    $commerce->shouldReceive('reserve')->once()->with($session->closure_operation_id, 'school:'.test()->school, 30000, 'ai.run:tutor_realtime_media', 900)
        ->andReturnUsing(function () use ($reservation) {
            expect(DB::transactionLevel())->toBe(0);

            return ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String());
        });
    if ($willCapture) {
        $commerce->shouldReceive('capture')->once()->andReturnUsing(function (string $operation, string $id, int $amount) use ($reservation) {
            expect(DB::transactionLevel())->toBe(0)->and($id)->toBe($reservation)->and($amount)->toBe(30000);

            return ReservationAnswer::settled('captured', $reservation);
        });
    } else {
        $commerce->shouldNotReceive('capture');
    }
    $commerce->shouldNotReceive('release');
    app()->instance(CommerceReservations::class, $commerce);
}

it('recovers a committed admission with a lost handle using the same prepared body operation and paid reservation', function (): void {
    closureWorkerScope(function (): void {
        $topic = InteractiveWorld::world()->topic();
        $knowledge = Mockery::mock(SessionKnowledgePort::class);
        $knowledge->shouldReceive('forTopic')->once()->andReturnUsing(function (): array {
            expect(DB::transactionLevel())->toBe(0);

            return ['text' => 'owner-selected knowledge', 'trace' => []];
        });
        app()->instance(SessionKnowledgePort::class, $knowledge);
        $session = workerClosure(['realtime_media_mode' => RealtimeMediaMode::AudioOnly, 'kb_topic_id' => $topic->id]);
        paidClosureFacts($session);
        $actual = app(AgentRunner::class);
        $runner = Mockery::mock(AgentRunner::class);
        $calls = 0;
        $runner->shouldReceive('run')->twice()->andReturnUsing(function ($request) use ($actual, &$calls) {
            $result = $actual->run($request);
            if (++$calls === 1) {
                throw new RuntimeException('lost admission commit acknowledgment');
            }

            return $result;
        });
        app()->instance(AgentRunner::class, $runner);
        $worker = app(ProcessSessionClosure::class);
        expect($worker->execute($this->school, $session->id))->toBe('deferred')
            ->and($session->refresh()->ai_task_id)->toBeNull()->and(AiTask::query()->count())->toBe(1);
        $body = $session->closure_request;
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $session->id))->toBe('queued')
            ->and($session->refresh()->closure_request)->toBe($body)->and(AiTask::query()->count())->toBe(1);
        workerExecute($session);
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $session->id))->toBe('finalized')
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole()->state)->toBe('captured')
            ->and(KnowledgeMapEntry::query()->sole()->sessions_count)->toBe(1)->and(closureEvents())->toBe(1);
    });
});

it('retains captured closure when current profile consent is revoked and finalizes once after regrant', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure(['realtime_media_mode' => RealtimeMediaMode::AudioOnly]);
        paidClosureFacts($session);
        $worker = app(ProcessSessionClosure::class);
        expect($worker->execute($this->school, $session->id))->toBe('queued');
        workerExecute($session);
        InteractiveWorld::world()->consent($this->actor, $this->student, $this->school, 'ai_behavior_analysis', false);
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $session->id))->toBe('deferred')
            ->and($session->refresh()->closure_state)->toBe('queued')->and($session->closure_finalized_at)->toBeNull()
            ->and(KnowledgeMapEntry::query()->count())->toBe(0)->and(closureEvents())->toBe(0)
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $this->school)->sole()->state)->toBe('captured');
        InteractiveWorld::world()->consent($this->actor, $this->student, $this->school, 'ai_behavior_analysis', true);
        $this->travel(61)->seconds();
        expect($worker->execute($this->school, $session->id))->toBe('finalized')
            ->and(KnowledgeMapEntry::query()->sole()->sessions_count)->toBe(1)->and(closureEvents())->toBe(1);
    });
});

it('rolls back profile event and final marker together when local publication fails and retries without provider replay', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('queued');
        workerExecute($session);
        $actual = app(EventBus::class);
        $events = Mockery::mock(EventBus::class);
        $events->shouldReceive('publish')->once()->andThrow(new RuntimeException('outbox persistence failed'));
        app()->instance(EventBus::class, $events);
        $this->travel(61)->seconds();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('deferred')
            ->and($session->refresh()->closure_finalized_at)->toBeNull()->and(KnowledgeMapEntry::query()->count())->toBe(0)
            ->and(closureEvents())->toBe(0);
        app()->instance(EventBus::class, $actual);
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
        $this->travel(61)->seconds();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('finalized')
            ->and(KnowledgeMapEntry::query()->sole()->sessions_count)->toBe(1)->and(closureEvents())->toBe(1);
    });
});

it('retains an uncertain provider after bounded closure failures without blind generation or payment compensation', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure(['realtime_media_mode' => RealtimeMediaMode::AudioOnly]);
        paidClosureFacts($session, false);
        $worker = app(ProcessSessionClosure::class);
        expect($worker->execute($this->school, $session->id))->toBe('queued');
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andThrow(new RuntimeException('lost provider reply'));
        app()->instance(LlmPort::class, $llm);
        workerExecute($session);
        for ($i = 0; $i < ProcessSessionClosure::MAX_ATTEMPTS; $i++) {
            $this->travel(901)->seconds();
            $worker->execute($this->school, $session->id);
        }
        expect($session->refresh()->closure_state)->toBe('operator_needed')->and($session->closure_attempts)->toBe(5)
            ->and($worker->execute($this->school, $session->id))->toBe('ignored')
            ->and(AiRunExecution::query()->where('ai_run_executions.school_id', $this->school)->sole()->state)->toBe(AiRunExecution::UNCERTAIN)
            ->and(closureEvents())->toBe(0)->and(KnowledgeMapEntry::query()->count())->toBe(0)
            ->and(AiTask::query()->count())->toBe(1);
    });
});

it('fences a stale admission worker when a newer lease holder links its same durable task', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        $actual = app(AgentRunner::class);
        $runner = Mockery::mock(AgentRunner::class);
        $interleave = true;
        $firstClaim = null;
        $runner->shouldReceive('run')->twice()->andReturnUsing(function ($request) use ($actual, $session, &$interleave, &$firstClaim) {
            $result = $actual->run($request);
            if ($interleave) {
                $interleave = false;
                $firstClaim = $session->refresh()->closure_claim_id;
                $this->travel(301)->seconds();
                expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('queued');
            }

            return $result;
        });
        app()->instance(AgentRunner::class, $runner);
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('queued')
            ->and($session->refresh()->closure_claim_id)->not->toBe($firstClaim)
            ->and($session->closure_error)->toBeNull()->and($session->closure_attempts)->toBe(1)
            ->and(AiTask::query()->count())->toBe(1)->and($session->ai_task_id)->not->toBeNull();
    });
});

it('recognizes a committed finalization after a lost commit acknowledgment without repeating its effects', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('queued');
        workerExecute($session);
        $armed = false;
        $lost = false;
        DB::listen(function (QueryExecuted $query) use (&$armed): void {
            if (str_starts_with($query->sql, 'update "ai_sessions"') && str_contains($query->sql, '"closure_finalized_at"')) {
                $armed = true;
            }
        });
        DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, function () use (&$armed, &$lost): void {
            if ($armed && ! $lost && DB::transactionLevel() === 0) {
                $lost = true;
                throw new RuntimeException('lost finalization commit acknowledgment');
            }
        });
        $this->travel(61)->seconds();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('finalized')
            ->and($lost)->toBeTrue()->and(KnowledgeMapEntry::query()->sole()->sessions_count)->toBe(1)
            ->and(closureEvents())->toBe(1)->and($session->refresh()->closure_error)->toBeNull()
            ->and(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('ignored');
    });
});

it('guards actual tutor output and records a single pedagogy audit at finalization', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('queued');
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andReturn(new LlmResult('{"answer":"Шаг 1: x = 4. Ответ: 4."}', 'test', 1, 1, 1));
        app()->instance(LlmPort::class, $llm);
        workerExecute($session);
        $this->travel(61)->seconds();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('finalized');
        $first = app(CloseSession::class)->execute($session->id, $this->actor);
        expect($first['pedagogy_tag'])->toBe('socratic_guard_hit')->and($first)->not->toHaveKey('answer')
            ->and(app(CloseSession::class)->execute($session->id, $this->actor))->toBe($first)
            ->and(LocalAuditRow::query()->where('action', 'aicore.session.socratic_guard_hit')->where('object_id', $session->id)->count())->toBe(1);
    });
});

it('refuses wrong scope and caller transactions before admission and leaves unrelated active sessions untouched', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        $worker = app(ProcessSessionClosure::class);
        expect(fn () => $worker->execute((string) Str::uuid7(), $session->id))->toThrow(LogicException::class)
            ->and(fn () => DB::transaction(fn () => $worker->execute($this->school, $session->id)))->toThrow(LogicException::class, 'outside a transaction')
            ->and(AiTask::query()->count())->toBe(0)->and($session->refresh()->closure_claim_id)->toBeNull();
    });
});

it('retains used worker claim schema during rollback and round trips an unused claim column', function (): void {
    $migration = require dirname((new ReflectionClass(AiSession::class))->getFileName(), 5).'/database/migrations/2026_10_16_170000_fence_session_closure_claims.php';
    $migration->down();
    expect(Schema::hasColumn('ai_sessions', 'closure_claim_id'))->toBeFalse();
    $migration->up();
    closureWorkerScope(function () use ($migration): void {
        $session = workerClosure();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('queued');
        $claim = $session->refresh()->closure_claim_id;
        try {
            $migration->down();
            $this->fail('Used session worker custody was discarded.');
        } catch (QueryException $error) {
            expect($error->errorInfo[0] ?? null)->toBe('23514');
        }
        expect($session->refresh()->closure_claim_id)->toBe($claim);
    });
});

it('commits output crisis routing once with finalized refusal before any repeated public read', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('queued');
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldReceive('complete')->once()->andReturn(new LlmResult('{"answer":"я хочу умереть"}', 'test', 1, 1, 1));
        app()->instance(LlmPort::class, $llm);
        workerExecute($session);
        $this->travel(61)->seconds();
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('finalized')
            ->and(AiCrisisEvent::query()->where('ai_session_id', $session->id)->count())->toBe(1)
            ->and(app(CloseSession::class)->execute($session->id, $this->actor))->toBe(['message' => OutputSafetyFilter::REFUSAL])
            ->and(app(CloseSession::class)->execute($session->id, $this->actor))->toHaveKey('message')
            ->and(AiCrisisEvent::query()->where('ai_session_id', $session->id)->count())->toBe(1);
    });
});

it('refuses an unrelated runner task instead of adopting it into the saved session operation', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        $other = AiTask::factory()->create(['agent_id' => AiAgent::query()->where('code', 'tutor')->sole()->id, 'agent_code' => 'tutor', 'school_id' => $this->school, 'student_id' => UserRef::create()->id,
            'initiated_by' => $this->actor, 'subject_type' => 'ai_session', 'subject_id' => (string) Str::uuid7()]);
        $runner = Mockery::mock(AgentRunner::class);
        $runner->shouldReceive('run')->once()->andReturn(new AgentRunHandle($other->id, 'queued'));
        app()->instance(AgentRunner::class, $runner);
        expect(app(ProcessSessionClosure::class)->execute($this->school, $session->id))->toBe('deferred')
            ->and($session->refresh()->ai_task_id)->toBeNull()->and($session->closure_state)->toBe('pending')
            ->and($session->closure_operation_id)->not->toBeNull()->and(closureEvents())->toBe(0)
            ->and(KnowledgeMapEntry::query()->count())->toBe(0);
    });
});

it('runs the native explicit-school console entrypoint and selects only due closure work', function (): void {
    closureWorkerScope(function (): void {
        $session = workerClosure();
        expect(Artisan::call('ai:sessions:process', ['schoolId' => $this->school]))->toBe(0)
            ->and($session->refresh()->closure_state)->toBe('queued')->and(AiTask::query()->count())->toBe(1);
        $claim = $session->closure_claim_id;
        expect(Artisan::call('ai:sessions:process', ['schoolId' => $this->school]))->toBe(0)
            ->and($session->refresh()->closure_claim_id)->toBe($claim);
        workerExecute($session);
        $this->travel(61)->seconds();
        expect(Artisan::call('ai:sessions:process', ['schoolId' => $this->school]))->toBe(0)
            ->and($session->refresh()->closure_state)->toBe('finalized')
            ->and(KnowledgeMapEntry::query()->sole()->sessions_count)->toBe(1);
    });
});

it('school closure processing refuses a visible platform session without claiming it', function (): void {
    $platform = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiSession::query()->create([
        'school_id' => null, 'student_id' => $this->student, 'initiated_by' => $this->actor,
        'status' => 'ended', 'closure_state' => 'pending', 'started_at' => now()->subMinutes(3), 'ended_at' => now(),
        'closure_operation_id' => (string) Str::uuid7(), 'closure_snapshot' => ['tasks_total' => 1],
    ]));
    closureWorkerScope(function () use ($platform): void {
        expect(AiSession::query()->whereKey($platform->id)->exists())->toBeTrue()
            ->and(fn () => app(ProcessSessionClosure::class)->execute($this->school, $platform->id))->toThrow(ModelNotFoundException::class)
            ->and(Artisan::call('ai:sessions:process', ['schoolId' => $this->school]))->toBe(0)
            ->and($platform->refresh()->closure_claim_id)->toBeNull()->and($platform->closure_state)->toBe('pending');
    });
});
