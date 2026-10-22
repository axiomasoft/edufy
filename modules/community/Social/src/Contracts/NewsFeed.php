<?php

declare(strict_types=1);

namespace Social\Contracts;

/** Read-only news references from the owner's current PostMeta rows. */
interface NewsFeed
{
    /** @return list<string> Latest 200 school news refs, newest first; publication is checked by SocialPort. */
    public function newsPostRefs(string $schoolId): array;
}
