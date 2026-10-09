<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

final readonly class SubmitForQa
{
    public function __construct(private FireContentModuleEdge|false|null $edges = null) {}

    public function execute(string $moduleId, ?string $actorId = null): string
    {
        return \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->edges, \ContentStudio\Application\Content\Pipeline\FireContentModuleEdge::class)->execute(edge: 'module.submit_qa', moduleId: $moduleId, actorId: $actorId);
    }
}
