<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Content;

use ContentStudio\Application\Ports\Ai\PublishedModuleReader;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class PublishedModuleEloquentReader implements PublishedModuleReader
{
    public function isPublished(string $moduleId): bool
    {
        OwnerAdmission::require('content.infrastructure.content.publishedmoduleeloquentreader.isPublished');

        return CntModule::query()
            ->whereKey($moduleId)
            ->where('status', ContentModuleStatus::Published->value)
            ->exists();
    }
}
