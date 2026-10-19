<?php

declare(strict_types=1);

namespace Showcase\Database\Factories;

use Showcase\Domain\Models\Site;

final class SiteRecords
{
    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes = []): Site
    {
        return Site::factory()->create($attributes);
    }
}
