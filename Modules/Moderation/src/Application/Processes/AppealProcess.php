<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Platform\Contracts\StateMachinePort;

final readonly class AppealProcess
{
    public function __construct(private StateMachinePort $machines) {}

    /** @param array<string, mixed> $payload */
    public function submit(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'sanctions.appeal_submit', subjectType: 'mod_appeal', payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $appealId, array $payload, ?string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'mod_appeal', subjectId: $appealId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }
}
