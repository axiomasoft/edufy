<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use Platform\Contracts\StateMachinePort;

final readonly class FireContentModuleEdge
{
    public function __construct(private StateMachinePort $machines) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $edge, string $moduleId, ?string $actorId, array $payload = []): string
    {
        return $this->machines->fire(
            edge: $edge,
            subjectType: 'cnt_module',
            subjectId: $moduleId,
            actorId: $actorId,
            payload: [...$payload, '_actor_id' => $actorId],
        );
    }
}
