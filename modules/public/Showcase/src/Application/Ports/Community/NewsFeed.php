<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Community-confirmed public news references of a school, newest first. */
interface NewsFeed
{
    public function newsPostRefs(string $schoolId): array;
}
