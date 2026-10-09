<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;

final readonly class PublishModule
{
    public function __construct(
        private FireContentModuleEdge|false|null $edges = null,
        private ModulePublicationContext|false|null $context = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $moduleId, ?string $actorId = null, array $payload = []): PublicationReport
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->context, \ContentStudio\Application\Content\Publication\ModulePublicationContext::class)->reset();

        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->edges, \ContentStudio\Application\Content\Pipeline\FireContentModuleEdge::class)->execute(
            edge: 'module.publish',
            moduleId: $moduleId,
            actorId: $actorId,
            payload: $payload,
        );

        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->context, \ContentStudio\Application\Content\Publication\ModulePublicationContext::class)->report;
    }
}
