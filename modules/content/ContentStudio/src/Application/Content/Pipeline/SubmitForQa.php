<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class SubmitForQa
{
    public function __construct(private FireContentModuleEdge|false|null $edges = null) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return OwnerAdmission::resolve($this->edges, FireContentModuleEdge::class)->execute(edge: 'module.submit_qa', moduleId: $moduleId, actorId: $actorId);
    }
}
