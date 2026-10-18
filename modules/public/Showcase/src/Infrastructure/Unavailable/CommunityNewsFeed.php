<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Community\NewsFeed;

/** A2.5: community capability is not available in the public service until pending:C5.2; every call throws before any SQL/IO. */
final class CommunityNewsFeed implements NewsFeed
{
    public function newsPostRefs(string $schoolId): array
    {
        throw new CapabilityUnavailable('public.community.news_feed.newsPostRefs', 'community', 'pending:public.community.news_feed.newsPostRefs');
    }
}
