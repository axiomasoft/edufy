<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** Current privacy granting-role facts from Identity; actor authentication remains with the acting owner. */
interface PrivacyReviewAuthority
{
    /** Returns the granting role; throws when the explicit contour is unauthorized. */
    public function authorize(string $actorId, bool $platformOnly = false): string;
}
