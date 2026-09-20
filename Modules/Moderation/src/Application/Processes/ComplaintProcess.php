<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Platform\Contracts\StateMachinePort;

final readonly class ComplaintProcess
{
    public function __construct(private StateMachinePort $machines) {}

    /** @param array<string, mixed> $payload */
    public function report(array $payload, string $actorId): string
    {
        return $this->machines->create(edge: 'sanctions.report', subjectType: 'mod_complaint', payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $reportId, array $payload, ?string $actorId): string
    {
        return $this->machines->fire(edge: $edge, subjectType: 'mod_complaint', subjectId: $reportId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }
}
