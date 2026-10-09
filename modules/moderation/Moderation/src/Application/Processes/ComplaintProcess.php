<?php

declare(strict_types=1);

namespace Moderation\Application\Processes;

use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class ComplaintProcess
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function report(array $payload, string $actorId): string
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.processes.complaintprocess.report');
        return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->create(edge: 'sanctions.report', subjectType: 'mod_complaint', payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $reportId, array $payload, ?string $actorId): string
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.processes.complaintprocess.fire');
        return \Moderation\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(edge: $edge, subjectType: 'mod_complaint', subjectId: $reportId, actorId: $actorId, payload: [...$payload, '_actor_id' => $actorId]);
    }
}
