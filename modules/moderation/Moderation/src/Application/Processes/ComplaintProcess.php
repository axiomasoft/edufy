<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ComplaintProcess
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function report(array $payload, string $actorId): string
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.processes.complaintprocess.report', 'moderation');

        return app(SchoolSanctionAdmission::class)->execute('sanctions.report', 'mod_complaint', null, $payload, $actorId,
            fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->create(edge: 'sanctions.report', subjectType: 'mod_complaint', payload: $payload, actorId: $actorId));
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $reportId, array $payload, ?string $actorId): string
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.processes.complaintprocess.fire', 'moderation');

        $payload = [...$payload, '_actor_id' => $actorId];

        return app(SchoolSanctionAdmission::class)->execute($edge, 'mod_complaint', $reportId, $payload, $actorId,
            fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(edge: $edge, subjectType: 'mod_complaint', subjectId: $reportId, actorId: $actorId, payload: $payload));
    }
}
