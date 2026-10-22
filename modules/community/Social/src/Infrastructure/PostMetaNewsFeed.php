<?php

declare(strict_types=1);

namespace Social\Infrastructure;

use Social\Contracts\NewsFeed;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;

final readonly class PostMetaNewsFeed implements NewsFeed
{
    public function newsPostRefs(string $schoolId): array
    {
        return PostMeta::query()
            ->where('school_id', $schoolId)
            ->where('kind', PostMetaKind::News)
            ->latest()
            ->orderByDesc('id')
            ->limit(200)
            ->pluck('sockit_post_ref')
            ->all();
    }
}
