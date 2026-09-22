<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Content;

use ContentStudio\Contracts\PublishedModuleReader;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;

final readonly class PublishedModuleEloquentReader implements PublishedModuleReader
{
    public function isPublished(string $moduleId): bool
    {
        return CntModule::query()
            ->whereKey($moduleId)
            ->where('status', ContentModuleStatus::Published->value)
            ->exists();
    }
}
