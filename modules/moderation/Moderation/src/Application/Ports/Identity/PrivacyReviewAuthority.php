<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/PrivacyReviewAuthority (owner: identity); disposition pending:B2.1 (A2.4). */
interface PrivacyReviewAuthority
{
    /** Returns the granting role; throws when the explicit contour is unauthorized. */
    public function authorize(string $actorId, bool $platformOnly = false): string;
}
