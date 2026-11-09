<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\StudentAgeReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Identity age reads refuse before IO when the owner client is not configured. */
final class IdentityStudentAgeReader implements StudentAgeReader
{
    public function ageYears(string $userId): ?int
    {
        throw new CapabilityUnavailable('ai.identity.student_age_reader.ageYears', 'identity', 'identity_wire_not_configured');
    }
}
