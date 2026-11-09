<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Domain\Events\AiSessionClosed;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\SessionControl;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class AbortSession
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $eventRegistry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $sessionId, ?string $actorId = null, string $reason = 'aborted'): void
    {
        OwnerAdmission::require('ai.application.interactive.abortsession.execute');
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        if (! SessionControl::allows($actorId, $session->toArray())) {
            throw new \LogicException('Session control requires its saved initiating actor.');
        }
        if ($session->status === AiSessionStatus::Aborted) {
            return;
        }

        OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'session.abort',
            subjectType: 'ai_session',
            subjectId: $sessionId,
            actorId: $actorId,
            payload: ['reason' => $reason, 'actor_id' => $actorId],
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function transitionAction(array $snapshot, array $payload): null
    {
        OwnerAdmission::require('ai.application.interactive.abortsession.transitionAction');
        $session = AiSession::query()->whereKey($this->sessionId(snapshot: $snapshot))->firstOrFail();
        $session->forceFill([
            'ended_at' => now(),
            'duration_sec' => (int) max(0, $session->started_at?->diffInSeconds(now()) ?? 0),
        ])->save();
        $actorId = $session->initiated_by;
        OwnerAdmission::resolve($this->events, EventBus::class)->publish(new AiSessionClosed(
            tenant: OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: OwnerAdmission::resolve($this->eventRegistry, EventRegistry::class),
            payload: ['session_id' => $session->id, 'status' => 'aborted'],
            actor: $actorId === null ? ['type' => 'system', 'id' => null] : ['type' => 'user', 'id' => $actorId],
        ));

        return null;
    }

    /** @param array<string, mixed> $snapshot */
    private function sessionId(array $snapshot): string
    {
        $id = $snapshot['id'] ?? null;
        if (! is_string($id)) {
            throw new \LogicException('Session snapshot must contain an id.');
        }

        return $id;
    }
}
