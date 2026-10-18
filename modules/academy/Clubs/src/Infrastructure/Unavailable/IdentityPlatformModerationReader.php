<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: identity capability is not available in the academy service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityPlatformModerationReader implements PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool
    {
        throw new CapabilityUnavailable('academy.identity.platform_moderation_reader.canReviewClubVetting', 'identity', 'pending:academy.identity.platform_moderation_reader.canReviewClubVetting');
    }

    public function actorIdsForClubVetting(): array
    {
        throw new CapabilityUnavailable('academy.identity.platform_moderation_reader.actorIdsForClubVetting', 'identity', 'pending:academy.identity.platform_moderation_reader.actorIdsForClubVetting');
    }
}
