<?php

declare(strict_types=1);

use AiCore\Application\Interactive\AbortSession;
use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\StartSession;
use AiCore\Application\Jobs\SweepIdleSessionsJob;
use AiCore\Contracts\PublishedModuleReader;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Tests\Support\AiPolicy;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
    AiPolicy::forPlatform(['realtime_tutor.default_variant' => 'audio_only']);
    $knowledge = Mockery::mock(SessionKnowledgePort::class);
    $knowledge->shouldReceive('forTopic')->andReturnUsing(function (): array {
        expect(DB::transactionLevel())->toBe(0);

        return ['text' => '', 'trace' => []];
    });
    app()->instance(SessionKnowledgePort::class, $knowledge);
});

afterEach(fn () => app(TenantContext::class)->clear());

require_once __DIR__.'/fixtures.php';
require_once __DIR__.'/../Lifecycle/support.php';

describe('AiSessionLifecycle', function (): void {
    it('school idle sweep leaves a visible platform session active', function (): void {
        $school = (string) Str::uuid7();
        $platform = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => AiSession::query()->create([
            'school_id' => null, 'student_id' => (string) Str::uuid7(), 'status' => 'active',
            'started_at' => now()->subHour(), 'updated_at' => now()->subHour(),
        ]));
        AiPolicy::forSchool($school);
        expect(app(SweepIdleSessionsJob::class)->sweep($school))->toBe(0);
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => expect($platform->refresh()->status)->toBe(AiSessionStatus::Active));
    });

    it('allows exactly active to ended, aborted, or expired and rejects four terminal edges', function (): void {
        $fixture = interactiveFixture();

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
            $ended = startInteractiveSession($fixture);
            app(CloseSession::class)->execute(sessionId: $ended, actorId: $fixture['actor']->id);

            $aborted = startInteractiveSession($fixture);
            app(AbortSession::class)->execute(sessionId: $aborted, actorId: $fixture['actor']->id);

            $expired = startInteractiveSession($fixture);
            app(StateMachinePort::class)->fire(
                edge: 'session.expire',
                subjectType: 'ai_session',
                subjectId: $expired,
                payload: ['actor_id' => null, 'reason' => 'test'],
            );

            expect(AiSession::query()->findOrFail($ended)->status)->toBe(AiSessionStatus::Ended)
                ->and(AiSession::query()->findOrFail($aborted)->status)->toBe(AiSessionStatus::Aborted)
                ->and(AiSession::query()->findOrFail($expired)->status)->toBe(AiSessionStatus::Expired);

            foreach ([
                [$ended, 'session.abort'],
                [$ended, 'session.expire'],
                [$aborted, 'session.end'],
                [$expired, 'session.end'],
            ] as [$sessionId, $edge]) {
                expect(fn () => app(StateMachinePort::class)->fire(
                    edge: $edge,
                    subjectType: 'ai_session',
                    subjectId: $sessionId,
                ))->toThrow(LogicException::class, 'Ребро недоступно');
            }
        });
    });

    it('rejects a direct SQL status update outside StateMachinePort', function (): void {
        $fixture = interactiveFixture();
        $sessionId = startInteractiveSession($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn () => expect(
            fn () => DB::table('ai_sessions')->where('id', $sessionId)->update(['status' => 'ended']),
        )->toThrow(LogicException::class, 'Прямой UPDATE status'));
    });

    it('denies missing consent and a draft course module before creating a session', function (): void {
        $withoutConsent = interactiveFixture(withConsent: false);
        app(TenantContext::class)->runFor(new TenantKey('school', $withoutConsent['school']->id), function () use ($withoutConsent): void {
            expect(fn () => app(StartSession::class)->execute(
                studentId: $withoutConsent['student']->id,
                schoolId: $withoutConsent['school']->id,
                topicKey: $withoutConsent['topic']->topicKey,
            ))->toThrow(ValidationException::class);
            expect(AiSession::query()->count())->toBe(0);
        });

        $fixture = interactiveFixture();
        // Consumer admission uses the owning Content fact; actual draft/publish storage belongs to Content.
        $draftId = (string) Str::uuid7();
        $modules = Mockery::mock(PublishedModuleReader::class);
        $modules->shouldReceive('isPublished')->once()->with($draftId)->andReturnFalse();
        app()->instance(PublishedModuleReader::class, $modules);
        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $draftId): void {
            expect(fn () => app(StartSession::class)->execute(
                studentId: $fixture['student']->id,
                schoolId: $fixture['school']->id,
                contentModuleId: $draftId,
            ))->toThrow(ValidationException::class, 'опубликованного модуля');
        });
    });

    it('uses the real AgentRunner output and double close creates exactly one run', function (): void {
        $fixture = interactiveFixture();
        $sessionId = startInteractiveSession($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $sessionId): void {
            $first = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $fixture['actor']->id);
            expect($first)->toBe([])->and(app(CloseSession::class)->execute($sessionId, $fixture['actor']->id))->toBe([]);
            completeInteractiveSession($fixture['school']->id, $sessionId);
            $first = app(CloseSession::class)->execute($sessionId, $fixture['actor']->id);
            $second = app(CloseSession::class)->execute(sessionId: $sessionId, actorId: $fixture['actor']->id);
            $session = AiSession::query()->findOrFail($sessionId);
            $task = AiTask::query()->findOrFail($session->ai_task_id);

            expect($first['preview'] ?? null)->toBe('stub')
                ->and($second)->toBe($first)
                ->and($task->status)->toBe(AiTaskStatus::Completed)
                ->and($task->model)->toBe('fake-llm')
                ->and(AiTask::query()->where('subject_type', 'ai_session')->where('subject_id', $sessionId)->count())->toBe(1)
                ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->count())->toBe(1)
                ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->sole()->actor_type)->toBe('user')
                ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->sole()->actor_id)->toBe($fixture['actor']->id);
        });
    });

    it('expires idle sessions with an aggregate and is idempotent', function (): void {
        $fixture = interactiveFixture();
        $sessionId = startInteractiveSession($fixture);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($sessionId): void {
            $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
            $session->timestamps = false;
            $session->forceFill([
                'tasks_total' => 3,
                'tasks_completed' => 2,
                'updated_at' => now()->subHours(2),
            ])->save();
        });

        expect(app(SweepIdleSessionsJob::class)->sweep($fixture['school']->id))->toBe(1)
            ->and(app(SweepIdleSessionsJob::class)->sweep($fixture['school']->id))->toBe(0);

        app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($sessionId, $fixture): void {
            completeInteractiveSession($fixture['school']->id, $sessionId);
            $session = AiSession::query()->findOrFail($sessionId);
            $task = AiTask::query()->findOrFail($session->ai_task_id);
            $payload = DB::table('ai_task_payloads')->where('ai_task_id', $task->id)->value('input');
            $decoded = is_string($payload) ? json_decode($payload, true, flags: JSON_THROW_ON_ERROR) : $payload;

            expect($session->status)->toBe(AiSessionStatus::Expired)
                ->and($decoded['aggregate'] ?? null)->toMatchArray(['tasks_total' => 3, 'tasks_completed' => 2])
                ->and(AiTask::query()->where('subject_id', $sessionId)->count())->toBe(1)
                ->and($task->initiated_by)->toBe($fixture['actor']->id)
                ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->sole()->actor_type)->toBe('system')
                ->and(DB::table('carrier_outbox')->where('name', 'aicore.session.closed')->sole()->actor_id)->toBeNull();
        });
    });

    it('registers both interactive commands on the production console path', function (): void {
        expect(array_keys(Artisan::all()))->toContain('ai:sessions:sweep', 'ai:eval:tutor', 'ai:sessions:process');
    });
});
