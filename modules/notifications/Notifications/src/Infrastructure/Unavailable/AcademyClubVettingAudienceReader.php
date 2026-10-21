<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Academy\ClubVettingAudienceReader;

/** school.club_vetting_audience_reader.recipient_ids refuses before IO until the owning protocol is configured. */
final class AcademyClubVettingAudienceReader implements ClubVettingAudienceReader
{
    public function recipientIds(string $verificationId, string $status, ?string $resolutionKind = null): array
    {
        throw new CapabilityUnavailable('notifications.academy.club_vetting_audience_reader.recipientIds', 'school', 'pending:notifications.academy.club_vetting_audience_reader.recipientIds');
    }
}
