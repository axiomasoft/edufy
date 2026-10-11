<?php

declare(strict_types=1);

use AiCore\Contracts\CrisisReportData;
use AiCore\Contracts\CrisisReporter;
use AiCore\Domain\Enums\AgentCode;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiTask;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Moderation\Contracts\PrescreenGate;
use Moderation\Domain\Events\ModerationCrisisForkFailed;
use Notifications\Contracts\NotificationCategory;
use Notifications\Domain\Models\Notification;

require_once __DIR__.'/../AiCore/Lifecycle/support.php';
require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    crisisP10Seed();
});

it('creates crisis events for allow hold and reject verdicts independently', function (string $verdict, string $expectedState): void {
    $fixture = crisisP10Fixture();
    crisisP10BindPrescreenRunner(verdict: $verdict);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture, $expectedState): void {
        $result = app(PrescreenGate::class)->screen(request: crisisP10PrescreenRequest(fixture: $fixture));
        expect($result['state'])->toBe($expectedState);
    });

    crisisP10DeliverPending(schoolId: $fixture['school']->id);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function (): void {
        expect(AiCrisisEvent::query()->count())->toBe(1)
            ->and(Notification::query()->where('category', NotificationCategory::Crisis)->count())->toBeGreaterThanOrEqual(1);
    });
})->with([
    'allow' => ['allow', 'published'],
    'hold' => ['hold', 'held'],
    'reject' => ['reject', 'rejected'],
]);

it('keeps delivery when crisis fork fails and emits an alert event', function (): void {
    $fixture = crisisP10Fixture();
    $published = [];
    app()->instance(EventBus::class, new class($published) implements EventBus
    {
        public function __construct(private array &$published) {}

        public function publish(DomainEvent $event): void
        {
            $this->published[] = $event;
        }
    });
    app()->instance(CrisisReporter::class, new class implements CrisisReporter
    {
        public function report(CrisisReportData $data): string
        {
            throw new LogicException('fork unavailable');
        }
    });
    crisisP10BindPrescreenRunner(verdict: 'allow');
    Log::spy();

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        $result = app(PrescreenGate::class)->screen(request: crisisP10PrescreenRequest(fixture: $fixture));
        expect($result['state'])->toBe('published');
    });

    $forkFailures = array_values(array_filter($published, fn (DomainEvent $event): bool => $event instanceof ModerationCrisisForkFailed));
    expect($forkFailures)->toHaveCount(1);
    Log::shouldHaveReceived('warning')->once();
});

it('rejects crisis transition to awaiting_confirmation through the FSM', function (): void {
    $fixture = crisisP10Fixture();
    $task = app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), fn (): AiTask => aiCreateTask(
        schoolId: $fixture['school']->id,
        attributes: [
            'agent_code' => AgentCode::Crisis->value,
            'confirm_required' => false,
            'status' => AiTaskStatus::Running->value,
            'started_at' => now(),
        ],
    ));

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($task): void {
        expect(fn () => app(StateMachinePort::class)->fire(
            edge: 'task.await_confirmation',
            subjectType: 'ai_task',
            subjectId: $task->id,
            payload: ['output' => ['risk' => 'high']],
        ))->toThrow(LogicException::class, 'Guard отклонил переход.');
    });
});

it('does not fork when prescreen output has no crisis risk label', function (): void {
    $fixture = crisisP10Fixture();
    crisisP10BindPrescreenRunner(verdict: 'allow', withRisk: false);

    app(TenantContext::class)->runFor(new TenantKey('school', $fixture['school']->id), function () use ($fixture): void {
        app(PrescreenGate::class)->screen(request: crisisP10PrescreenRequest(fixture: $fixture));
        expect(AiCrisisEvent::query()->count())->toBe(0);
    });
});
