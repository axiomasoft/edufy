<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityPrivacyReviewAuthority implements PrivacyReviewAuthority
{
    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        throw new CapabilityUnavailable('moderation.identity.privacy_review_authority.authorize', 'identity', 'pending:moderation.identity.privacy_review_authority.authorize');
    }
}
