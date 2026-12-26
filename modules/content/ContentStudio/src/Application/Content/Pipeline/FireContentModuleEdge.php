<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class FireContentModuleEdge
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $edge, string $moduleId, ?string $actorId, array $payload = []): string
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.pipeline.firecontentmoduleedge.execute', 'content');

        return RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: $edge,
            subjectType: 'cnt_module',
            subjectId: $moduleId,
            actorId: $actorId,
            payload: [...$payload, '_actor_id' => $actorId],
        );
    }
}
