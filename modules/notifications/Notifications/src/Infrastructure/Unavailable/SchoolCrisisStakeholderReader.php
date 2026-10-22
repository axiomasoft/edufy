<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\School\CrisisStakeholderReader;

/** Missing configured School endpoint; never reconstruct current parent authority locally. */
final class SchoolCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function recipientUserIds(string $studentId, array $roles): array
    {
        throw new CapabilityUnavailable('notifications.school.crisis_stakeholder_reader.recipientUserIds', 'school', 'school_wire_not_configured');
    }
}
