<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/PublishedModuleReader (owner: ai); requires the owning protocol configuration. */
interface PublishedModuleReader
{
    public function isPublished(string $moduleId): bool;
}
