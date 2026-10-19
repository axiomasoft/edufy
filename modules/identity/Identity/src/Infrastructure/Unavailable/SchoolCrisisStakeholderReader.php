<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Identity\Application\Ports\School\CrisisStakeholderReader;

final readonly class SchoolCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function recipientUserIds(string $studentId, array $roles): array
    {
        throw new CapabilityUnavailable('identity.school.crisis_stakeholder_reader.recipientUserIds', 'school', 'school_wire_not_configured');
    }
}
