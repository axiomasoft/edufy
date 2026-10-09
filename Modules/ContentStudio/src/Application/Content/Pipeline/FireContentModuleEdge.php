<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use Platform\Contracts\StateMachinePort;

final readonly class FireContentModuleEdge
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $edge, string $moduleId, ?string $actorId, array $payload = []): string
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.firecontentmoduleedge.execute');
        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Platform\Contracts\StateMachinePort::class)->fire(
            edge: $edge,
            subjectType: 'cnt_module',
            subjectId: $moduleId,
            actorId: $actorId,
            payload: [...$payload, '_actor_id' => $actorId],
        );
    }
}
