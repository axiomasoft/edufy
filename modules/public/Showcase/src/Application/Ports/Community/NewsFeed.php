<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** A2.5 consumer port (community capability, pending:C5.2): references of a school's news posts, newest first (replaces a direct Social PostMeta query) */
interface NewsFeed
{
    public function newsPostRefs(string $schoolId): array;
}
