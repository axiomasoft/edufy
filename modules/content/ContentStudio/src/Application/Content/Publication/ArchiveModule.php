<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Publication;

use ContentStudio\Application\Content\Pipeline\FireContentModuleEdge;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class ArchiveModule
{
    public function __construct(private FireContentModuleEdge|false|null $edges = null) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->edges, FireContentModuleEdge::class)->execute(edge: 'module.archive', moduleId: $moduleId, actorId: $actorId);
    }
}
