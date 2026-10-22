<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Academy;

/** Club verification recipients resolved by school.audience.resolve in the explicit current contour. */
interface ClubVettingAudienceReader
{
    /** @return list<string> */
    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array;
}
