<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: identity capability is not available in the ai service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityPrivacyReviewAuthority implements PrivacyReviewAuthority
{
    public function authorize(string $actorId, bool $platformOnly = false): string
    {
        throw new CapabilityUnavailable('ai.identity.privacy_review_authority.authorize', 'identity', 'pending:B2.1');
    }
}
