<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;

final readonly class PublishModule
{
    public function __construct(
        private FireContentModuleEdge $edges,
        private ModulePublicationContext $context,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $moduleId, ?string $actorId = null, array $payload = []): PublicationReport
    {
        $this->context->reset();

        $this->edges->execute(
            edge: 'module.publish',
            moduleId: $moduleId,
            actorId: $actorId,
            payload: $payload,
        );

        return $this->context->report;
    }
}
