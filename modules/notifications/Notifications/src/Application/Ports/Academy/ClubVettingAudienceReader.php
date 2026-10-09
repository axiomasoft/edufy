<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubVettingAudienceReader (owner: academy); disposition pending:C3.1 (A2.4). */
interface ClubVettingAudienceReader
{
    /** @return list<string> */
    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array;
}
