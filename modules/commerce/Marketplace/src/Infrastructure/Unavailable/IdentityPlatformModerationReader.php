<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\PlatformModerationReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityPlatformModerationReader implements PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool
    {
        throw new CapabilityUnavailable('commerce.identity.platform_moderation_reader.canReviewClubVetting', 'identity', 'pending:commerce.identity.platform_moderation_reader.canReviewClubVetting');
    }

    public function actorIdsForClubVetting(): array
    {
        throw new CapabilityUnavailable('commerce.identity.platform_moderation_reader.actorIdsForClubVetting', 'identity', 'pending:commerce.identity.platform_moderation_reader.actorIdsForClubVetting');
    }
}
