<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Identity\PlatformModerationReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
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
