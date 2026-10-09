<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Content;

use AiCore\Contracts\PublishedModuleReader;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;

final readonly class PublishedModuleEloquentReader implements PublishedModuleReader
{
    public function isPublished(string $moduleId): bool
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.content.publishedmoduleeloquentreader.isPublished');
        return CntModule::query()
            ->whereKey($moduleId)
            ->where('status', ContentModuleStatus::Published->value)
            ->exists();
    }
}
