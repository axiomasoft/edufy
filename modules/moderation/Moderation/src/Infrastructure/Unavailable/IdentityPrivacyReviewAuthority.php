<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Identity\PrivacyReviewAuthority;

/** A2.4: identity capability is not available in the moderation service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityPrivacyReviewAuthority implements PrivacyReviewAuthority
{
    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        throw new CapabilityUnavailable('moderation.identity.privacy_review_authority.authorize', 'identity', 'pending:moderation.identity.privacy_review_authority.authorize');
    }
}
