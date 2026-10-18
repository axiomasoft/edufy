<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/PrivacyReviewAuthority (owner: identity); owner integration pending. */
interface PrivacyReviewAuthority
{
    /** Returns the granting role; throws when the explicit contour is unauthorized. */
    public function authorize(string $actorId, bool $platformOnly = false): string;
}
