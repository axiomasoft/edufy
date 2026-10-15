<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Contracts\PlatformModerationReader;

/** No positive platform moderation provider exists in this service; absence is not an answered denial. */
final readonly class UnavailablePlatformModerationReader implements PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool
    {
        throw new CapabilityUnavailable('identity.platform_moderation', 'identity', 'platform_moderation_provider_not_implemented');
    }

    public function actorIdsForClubVetting(): array
    {
        throw new CapabilityUnavailable('identity.platform_moderation', 'identity', 'platform_moderation_provider_not_implemented');
    }
}
