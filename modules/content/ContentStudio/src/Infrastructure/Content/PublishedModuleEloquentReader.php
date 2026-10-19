<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Content;

use ContentStudio\Application\Content\Publication\ModuleReadAuthority;
use ContentStudio\Application\Ports\Ai\PublishedModuleReader;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class PublishedModuleEloquentReader implements PublishedModuleReader
{
    public function isPublished(string $moduleId): bool
    {
        OwnerAdmission::require('content.infrastructure.content.publishedmoduleeloquentreader.isPublished');

        return app(ModuleReadAuthority::class)->allows($moduleId);
    }
}
