<?php

declare(strict_types=1);

namespace Clubs\Contracts;

interface ClubVettingAudienceReader
{
    /** @return list<string> */
    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array;
}
