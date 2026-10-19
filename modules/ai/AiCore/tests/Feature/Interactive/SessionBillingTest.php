<?php

declare(strict_types=1);

use AiCore\Application\Interactive\CloseSession;
use AiCore\Application\Interactive\ProcessSessionClosure;
use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Contracts\SessionKnowledgePort;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once __DIR__.'/fixtures.php';
require_once __DIR__.'/../Lifecycle/support.php';

beforeEach(function (): void {
    seedAiDurableLifecycle();
    $knowledge = Mockery::mock(SessionKnowledgePort::class);
    $knowledge->shouldReceive('forTopic')->once()->andReturnUsing(function (): array {
        expect(DB::transactionLevel())->toBe(0);

        return ['text' => '', 'trace' => []];
    });
    app()->instance(SessionKnowledgePort::class, $knowledge);
});

afterEach(fn () => app(TenantContext::class)->clear());

it('bills one tutor_realtime_media run with the session aggregate', function (): void {
    $fixture = interactiveFixture();
    $sessionId = startInteractiveSession($fixture);
    $school = $fixture['school']->id;
    $actor = $fixture['actor']->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($sessionId, $school, $actor): void {
        AiSession::query()->whereKey($sessionId)->update(['started_at' => now()->subMinutes(3)]);
        expect(app(CloseSession::class)->execute($sessionId, $actor))->toBe([]);
        $session = AiSession::query()->findOrFail($sessionId);
        $reservation = (string) Str::uuid7();
        // AI consumes an explicit owner answer. Commerce balance/overspend assertions stay in Commerce tests.
        $commerce = Mockery::mock(CommerceReservations::class);
        $commerce->shouldReceive('reserve')->once()->with($session->closure_operation_id, 'school:'.$school, 30000, 'ai.run:tutor_realtime_media', 900)
            ->andReturnUsing(function () use ($reservation): ReservationAnswer {
                expect(DB::transactionLevel())->toBe(0);

                return ReservationAnswer::reserved($reservation, now()->addMinutes(15)->toIso8601String());
            });
        $commerce->shouldReceive('capture')->once()->andReturnUsing(function (string $operation, string $id, int $amount) use ($reservation): ReservationAnswer {
            expect(DB::transactionLevel())->toBe(0)->and($id)->toBe($reservation)->and($amount)->toBe(30000);

            return ReservationAnswer::settled('captured', $reservation);
        });
        $commerce->shouldNotReceive('release');
        app()->instance(CommerceReservations::class, $commerce);
        completeInteractiveSession($school, $sessionId);
        $first = app(CloseSession::class)->execute($sessionId, $actor);
        $second = app(CloseSession::class)->execute($sessionId, $actor);
        $session->refresh();
        $task = AiTask::query()->findOrFail($session->ai_task_id);
        expect($second)->toBe($first)->and($first['preview'])->toBe('stub')
            ->and($task->agent_code)->toBe(AgentCode::TutorRealtimeMedia->value)
            ->and($task->subject_type)->toBe('ai_session')->and($task->subject_id)->toBe($sessionId)
            ->and($task->operation_id)->toBe($session->closure_operation_id)
            ->and(AiTask::query()->where('subject_id', $sessionId)->count())->toBe(1)
            ->and($task->estimate)->toBe('3.0000')->and($task->credits_cost)->toBe('3.0000')
            ->and(AiRunIntent::query()->where('ai_run_intents.school_id', $school)->sole()->state)->toBe('captured')
            ->and(app(ProcessSessionClosure::class)->execute($school, $sessionId))->toBe('ignored');
    });
});
