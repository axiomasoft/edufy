<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;

final readonly class ArchiveModule
{
    public function __construct(private FireContentModuleEdge $edges) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return $this->edges->execute(edge: 'module.archive', moduleId: $moduleId, actorId: $actorId);
    }
}
