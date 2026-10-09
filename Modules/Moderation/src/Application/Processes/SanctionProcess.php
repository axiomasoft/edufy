<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class SanctionProcess
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function issue(array $payload, string $actorId): string
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.processes.sanctionprocess.issue');
        return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->create(edge: 'sanctions.issue', subjectType: 'mod_sanction', payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $sanctionId, array $payload, ?string $actorId): string
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.processes.sanctionprocess.fire');
        return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(edge: $edge, subjectType: 'mod_sanction', subjectId: $sanctionId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }
}
