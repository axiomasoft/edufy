<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;

final readonly class ArchiveModule
{
    public function __construct(private FireContentModuleEdge|false|null $edges = null) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->edges, \ContentStudio\Application\Content\Pipeline\FireContentModuleEdge::class)->execute(edge: 'module.archive', moduleId: $moduleId, actorId: $actorId);
    }
}
