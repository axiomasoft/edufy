<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Manifest;

use ContentStudio\Domain\Content\ValueObjects\ProductionManifest;

/** Живой журнал генераций до снятия манифеста при публикации (P12.5). */
final readonly class ProductionLogView
{
    public function __construct(private CollectModuleProductionSnapshot $collector) {}

    public function forModule(string $moduleId): ProductionManifest
    {
        return $this->collector->collect(moduleId: $moduleId);
    }
}
