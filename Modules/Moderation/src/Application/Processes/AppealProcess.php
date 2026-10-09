<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class AppealProcess
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function submit(array $payload, string $actorId): string
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.processes.appealprocess.submit');
        return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->create(edge: 'sanctions.appeal_submit', subjectType: 'mod_appeal', payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $appealId, array $payload, ?string $actorId): string
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.processes.appealprocess.fire');
        return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(edge: $edge, subjectType: 'mod_appeal', subjectId: $appealId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }
}
