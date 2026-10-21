<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubVettingAudienceReader (owner: school); school.club_vetting_audience_reader.recipient_ids remains unavailable until configured. */
interface ClubVettingAudienceReader
{
    /** @return list<string> */
    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array;
}
