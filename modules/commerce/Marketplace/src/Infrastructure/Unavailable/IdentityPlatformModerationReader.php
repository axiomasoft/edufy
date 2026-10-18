<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\PlatformModerationReader;

/** A2.4: identity capability is not available in the commerce service until pending:B2.1; every call throws before any SQL/IO. */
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
