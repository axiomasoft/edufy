<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Legal;

use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class ApproveSource
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $sourceId, string $actorId, array $payload): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.knowledge.legal.approvesource.execute');
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'kb_source.approve',
            subjectType: 'kb_source',
            subjectId: $sourceId,
            actorId: $actorId,
            payload: $payload,
        );
    }
}
