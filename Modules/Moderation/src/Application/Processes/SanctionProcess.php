<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Platform\Contracts\StateMachinePort;

final readonly class SanctionProcess
{
    public function __construct(private StateMachinePort $machines) {}

    /** @param array<string, mixed> $payload */
    public function issue(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'sanctions.issue', subjectType: 'mod_sanction', payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $sanctionId, array $payload, ?string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'mod_sanction', subjectId: $sanctionId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }
}
