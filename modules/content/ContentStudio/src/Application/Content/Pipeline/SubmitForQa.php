<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class SubmitForQa
{
    public function __construct(private FireContentModuleEdge|false|null $edges = null) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->edges, FireContentModuleEdge::class)->execute(edge: 'module.submit_qa', moduleId: $moduleId, actorId: $actorId);
    }
}
