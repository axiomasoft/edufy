<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Consumer port for community news (owning protocol not configured): references of a school's news posts, newest first (replaces a direct Social PostMeta query) */
interface NewsFeed
{
    public function newsPostRefs(string $schoolId): array;
}
