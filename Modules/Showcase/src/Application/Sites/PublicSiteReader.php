<?php

declare(strict_types=1);

namespace Showcase\Application\Sites;

use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;
use Showcase\Domain\Models\Site;

final readonly class PublicSiteReader
{
    public function findPublishedBySlug(string $slug): Site
    {
        return Site::query()
            ->withoutGlobalScope(BelongsToSchoolScope::class)
            ->where(column: 'slug', operator: '=', value: $slug)
            ->where(column: 'is_published', operator: '=', value: true)
            ->firstOrFail();
    }
}
