<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

final readonly class RejectModule
{
    public function __construct(private FireContentModuleEdge $edges) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return $this->edges->execute(edge: 'module.reject', moduleId: $moduleId, actorId: $actorId);
    }
}
