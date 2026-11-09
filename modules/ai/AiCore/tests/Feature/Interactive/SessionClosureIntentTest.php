<?php

declare(strict_types=1);

use AiCore\Application\Interactive\AbortSession;
use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\Media\SessionCostAggregate;
use AiCore\Application\Interactive\StartSession;
use AiCore\Contracts\AgentRunner;
use AiCore\Contracts\AgentTaskReader;
use AiCore\Contracts\KnowledgeProfile;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\AiPolicy;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    AiPolicy::forPlatform();
    $this->school = SchoolRef::create()->id;
    $this->student = '01920000-0000-7000-8000-0000000000b1';
    $this->actor = '01920000-0000-7000-8000-0000000000b2';
    $runner = Mockery::mock(AgentRunner::class);
    $runner->shouldNotReceive('run');
    app()->instance(AgentRunner::class, $runner);
    $tasks = Mockery::mock(AgentTaskReader::class);
    $tasks->shouldNotReceive('output');
    app()->instance(AgentTaskReader::class, $tasks);
    $profile = Mockery::mock(KnowledgeProfile::class);
    $profile->shouldNotReceive('applyRunResult');
    app()->instance(KnowledgeProfile::class, $profile);
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
    OwnerRuntimeFixture::restore();
});

function closureSession(array $attributes = []): AiSession
{
    return AiSession::query()->create($attributes + [
        'student_id' => test()->student, 'initiated_by' => test()->actor, 'school_id' => test()->school,
        'status' => 'active', 'started_at' => now()->subMinutes(3),
        'realtime_media_mode' => RealtimeMediaMode::AudioOnly,
        'tasks_total' => 4, 'tasks_completed' => 3,
    ]);
}

it('commits one immutable local close request without generation output profile or money IO', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $session = closureSession();
        expect(app(CloseSession::class)->execute($session->id, $this->actor))->toBe([]);
        $session->refresh();
        $operation = $session->closure_operation_id;
        $ended = $session->ended_at;
        expect(Str::isUuid($operation))->toBeTrue()->and($session->status)->toBe(AiSessionStatus::Ended)
            ->and($session->closure_state)->toBe('pending')->and($session->ai_task_id)->toBeNull()
            ->and($session->closure_request)->toBeNull()->and($session->closure_finalized_at)->toBeNull()
            ->and($session->closure_snapshot['aggregate']['tasks_completed'])->toBe(3)
            ->and($session->closure_snapshot['initiated_by'])->toBe($this->actor)
            ->and($session->closure_snapshot['media_cost']['total_minutes'])->toBe('3.0000');
        $this->travel(30)->minutes();
        expect(app(CloseSession::class)->execute($session->id, $this->actor))->toBe([])
            ->and($session->refresh()->closure_operation_id)->toBe($operation)
            ->and($session->ended_at->equalTo($ended))->toBeTrue()
            ->and(SessionCostAggregate::fromSession($session)->estimate())->toBe('3.0000');
    });
});

it('checks the saved actor before active and repeated terminal calls and ignores a forged payload actor', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $session = closureSession();
        foreach ([null, (string) Str::uuid7()] as $actor) {
            expect(fn () => app(CloseSession::class)->execute($session->id, $actor))->toThrow(LogicException::class)
                ->and(fn () => app(AbortSession::class)->execute($session->id, $actor))->toThrow(LogicException::class)
                ->and(fn () => app(StateMachinePort::class)->fire('session.end', 'ai_session', $session->id, $actor, ['actor_id' => $this->actor]))->toThrow(LogicException::class);
        }
        expect($session->refresh()->status)->toBe(AiSessionStatus::Active);
        app(CloseSession::class)->execute($session->id, $this->actor);
        expect(fn () => app(CloseSession::class)->execute($session->id, (string) Str::uuid7()))->toThrow(LogicException::class)
            ->and(fn () => app(AbortSession::class)->execute($session->id, null))->toThrow(LogicException::class);
    });
});

it('captures the trusted start actor separately from caller payload and permits only that actor to abort', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $world = InteractiveWorld::bind();
        $world->enroll($this->school, $this->student);
        $world->consent($this->actor, $this->student, $this->school, 'personal_data');
        $topic = $world->topic();
        $id = app(StartSession::class)->execute($this->student, $this->school, topicKey: $topic->topicKey, actorId: $this->actor);
        expect(AiSession::query()->findOrFail($id)->initiated_by)->toBe($this->actor);
        app(AbortSession::class)->execute($id, $this->actor);
        app(AbortSession::class)->execute($id, $this->actor);
        expect(AiSession::query()->findOrFail($id)->status)->toBe(AiSessionStatus::Aborted)
            ->and(AiSession::query()->findOrFail($id)->closure_operation_id)->toBeNull()
            ->and(fn () => app(AbortSession::class)->execute($id, (string) Str::uuid7()))->toThrow(LogicException::class);
    });
});

it('allows console expiry without impersonation and retains unproven legacy work for an operator', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $session = closureSession(['initiated_by' => null]);
        expect(fn () => app(CloseSession::class)->execute($session->id, $this->actor))->toThrow(LogicException::class)
            ->and(fn () => app(StateMachinePort::class)->fire('session.expire', 'ai_session', $session->id, $this->actor))->toThrow(LogicException::class);
        app(StateMachinePort::class)->fire('session.expire', 'ai_session', $session->id);
        expect($session->refresh()->status)->toBe(AiSessionStatus::Expired)
            ->and($session->closure_state)->toBe('operator_needed')->and($session->initiated_by)->toBeNull()
            ->and($session->closure_error)->toBe('unproven_legacy_session');
    });
});

it('rolls back terminal status and intent together when the enclosing local operation fails', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $session = closureSession();
        expect(fn () => DB::transaction(function () use ($session): void {
            app(CloseSession::class)->execute($session->id, $this->actor);
            throw new RuntimeException('rollback close');
        }))->toThrow(RuntimeException::class, 'rollback close');
        expect($session->refresh()->status)->toBe(AiSessionStatus::Active)->and($session->closure_operation_id)->toBeNull();
    });
});

it('retains unresolved custody against deletion mutation and schema rollback', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $session = closureSession();
        app(CloseSession::class)->execute($session->id, $this->actor);
        $session->refresh();
        OwnerRuntimeFixture::connect();
        expect(DB::selectOne('SELECT session_user AS login')->login)->toBe('ai_runtime');
        foreach (['closure_operation_id' => (string) Str::uuid7(), 'initiated_by' => (string) Str::uuid7(), 'student_id' => (string) Str::uuid7(), 'closure_snapshot' => '{}'] as $field => $value) {
            try {
                DB::transaction(function () use ($session, $field, $value): void {
                    DB::connection()->getPdo()->prepare('UPDATE ai_sessions SET '.$field.' = ? WHERE id = ? AND school_id = ?')->execute([$value, $session->id, $this->school]);
                });
                $this->fail('Closure custody was rebound.');
            } catch (PDOException $error) {
                expect($error->errorInfo[0] ?? null)->toBe('23514');
            }
        }
        try {
            DB::transaction(fn () => $session->delete());
            $this->fail('Unresolved custody was deleted.');
        } catch (QueryException $error) {
            expect($error->errorInfo[0] ?? null)->toBe('23514');
        }
        OwnerRuntimeFixture::restore();
        $migration = require dirname((new ReflectionClass(AiSession::class))->getFileName(), 5).'/database/migrations/2026_10_16_160000_record_session_closure_intents.php';
        try {
            $migration->down();
            $this->fail('Used closure schema was discarded.');
        } catch (QueryException $error) {
            expect($error->errorInfo[0] ?? null)->toBe('23514');
        }
        expect(Schema::hasColumn('ai_sessions', 'closure_operation_id'))->toBeTrue()
            ->and($session->refresh()->closure_state)->toBe('pending');
    });
});

it('round trips unused closure schema preserving legacy null actor rows', function (): void {
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        $session = closureSession(['initiated_by' => null]);
        $migration = require dirname((new ReflectionClass(AiSession::class))->getFileName(), 5).'/database/migrations/2026_10_16_160000_record_session_closure_intents.php';
        $migration->down();
        expect(Schema::hasColumn('ai_sessions', 'closure_operation_id'))->toBeFalse();
        $migration->up();
        expect($session->refresh()->initiated_by)->toBeNull()->and($session->closure_state)->toBe('none');
    });
});
