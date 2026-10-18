<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Identity\PlatformModerationReader;

/** A2.4: identity capability is not available in the moderation service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityPlatformModerationReader implements PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool
    {
        throw new CapabilityUnavailable('moderation.identity.platform_moderation_reader.canReviewClubVetting', 'identity', 'pending:moderation.identity.platform_moderation_reader.canReviewClubVetting');
    }

    public function actorIdsForClubVetting(): array
    {
        throw new CapabilityUnavailable('moderation.identity.platform_moderation_reader.actorIdsForClubVetting', 'identity', 'pending:moderation.identity.platform_moderation_reader.actorIdsForClubVetting');
    }
}
