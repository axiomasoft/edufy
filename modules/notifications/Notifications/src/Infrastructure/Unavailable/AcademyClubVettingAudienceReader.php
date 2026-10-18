<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;

/** A2.4: academy capability is not available in the notifications service until pending:C3.1; every call throws before any SQL/IO. */
final class AcademyClubVettingAudienceReader implements ClubVettingAudienceReader
{
    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array
    {
        throw new CapabilityUnavailable('notifications.academy.club_vetting_audience_reader.recipientIds', 'academy', 'pending:notifications.academy.club_vetting_audience_reader.recipientIds');
    }
}
