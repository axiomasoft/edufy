<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Application\Ports\Community\NewsFeed;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class CommunityNewsFeed implements NewsFeed
{
    public function newsPostRefs(string $schoolId): array
    {
        throw new CapabilityUnavailable('public.community.news_feed.newsPostRefs', 'community', 'pending:public.community.news_feed.newsPostRefs');
    }
}
