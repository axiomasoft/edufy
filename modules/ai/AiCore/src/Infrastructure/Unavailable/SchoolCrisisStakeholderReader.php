<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\School\CrisisStakeholderReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing School configuration supplies no recipient facts. */
final class SchoolCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function recipientUserIds(string $studentId, array $roles): array
    {
        throw new CapabilityUnavailable('ai.school.crisis_stakeholder_reader.recipientUserIds', 'school', 'school_wire_not_configured');
    }
}
