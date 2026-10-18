<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubVettingAudienceReader (owner: academy); availability follows the configured owner protocol. */
interface ClubVettingAudienceReader
{
    /** @return list<string> */
    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array;
}
