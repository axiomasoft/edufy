<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

final readonly class SubmitForQa
{
    public function __construct(private FireContentModuleEdge $edges) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return $this->edges->execute(edge: 'module.submit_qa', moduleId: $moduleId, actorId: $actorId);
    }
}
