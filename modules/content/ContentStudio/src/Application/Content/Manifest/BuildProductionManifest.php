<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Manifest;

use ContentStudio\Domain\Content\ValueObjects\ProductionManifest;

final readonly class BuildProductionManifest
{
    public function __construct(private CollectModuleProductionSnapshot $collector) {}

    public function forModule(string $moduleId): ProductionManifest
    {
        return $this->collector->collect(moduleId: $moduleId);
    }
}
