<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class SanctionProcess
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function issue(array $payload, string $actorId): string
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.processes.sanctionprocess.issue', 'moderation');

        return app(SchoolSanctionAdmission::class)->execute('sanctions.issue', 'mod_sanction', null, $payload, $actorId,
            fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->create(edge: 'sanctions.issue', subjectType: 'mod_sanction', payload: $payload, actorId: $actorId));
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $sanctionId, array $payload, ?string $actorId): string
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.processes.sanctionprocess.fire', 'moderation');

        $payload = [...$payload, '_actor_id' => $actorId];

        return app(SchoolSanctionAdmission::class)->execute($edge, 'mod_sanction', $sanctionId, $payload, $actorId,
            fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(edge: $edge, subjectType: 'mod_sanction', subjectId: $sanctionId, actorId: $actorId, payload: $payload));
    }
}
