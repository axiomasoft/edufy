<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing Identity configuration supplies no privacy authority. */
final class IdentityPrivacyReviewAuthority implements PrivacyReviewAuthority
{
    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        throw new CapabilityUnavailable('ai.identity.privacy_review_authority.authorize', 'identity', 'identity_wire_not_configured');
    }
}
