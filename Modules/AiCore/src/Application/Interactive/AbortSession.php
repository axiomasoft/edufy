<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive;

use AiCore\Domain\Events\AiSessionClosed;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class AbortSession
{
    public function __construct(
        private StateMachinePort $machines,
        private EventBus $events,
        private EventRegistry $eventRegistry,
        private TenantContext $tenant,
    ) {}

    public function execute(string $sessionId, ?string $actorId = null, string $reason = 'aborted'): void
    {
        $session = AiSession::query()->whereKey($sessionId)->firstOrFail();
        if ($session->status === AiSessionStatus::Aborted) {
            return;
        }

        $this->machines->fire(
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
        $session = AiSession::query()->whereKey($this->sessionId(snapshot: $snapshot))->firstOrFail();
        $session->forceFill([
            'ended_at' => now(),
            'duration_sec' => (int) max(0, $session->started_at?->diffInSeconds(now()) ?? 0),
        ])->save();
        $actorId = is_string($payload['actor_id'] ?? null) ? $payload['actor_id'] : null;
        $this->events->publish(new AiSessionClosed(
            tenant: $this->tenant,
            registry: $this->eventRegistry,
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
