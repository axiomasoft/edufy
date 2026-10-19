<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class RejectSource
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $sourceId, string $actorId, array $payload): void
    {
        OwnerAdmission::require('content.application.knowledge.legal.rejectsource.execute');
        OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'kb_source.reject',
            subjectType: 'kb_source',
            subjectId: $sourceId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
