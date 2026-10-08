<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface PrivacyReviewAuthority
{
    /** Returns the granting role; throws when the explicit contour is unauthorized. */
    public function authorize(string $actorId, bool $platformOnly = false): string;
}
