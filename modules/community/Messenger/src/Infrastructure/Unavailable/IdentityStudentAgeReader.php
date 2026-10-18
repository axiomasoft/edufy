<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Identity\AgeBand;
use Messenger\Application\Ports\Identity\StudentAgeReader;

/** A2.5: identity capability is not available in the community service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityStudentAgeReader implements StudentAgeReader
{
    public function isMinor(string $studentId): ?bool
    {
        throw new CapabilityUnavailable('community.identity.student_age_reader.isMinor', 'identity', 'pending:community.identity.student_age_reader.isMinor');
    }

    public function ageBand(string $userId): AgeBand
    {
        throw new CapabilityUnavailable('community.identity.student_age_reader.ageBand', 'identity', 'pending:community.identity.student_age_reader.ageBand');
    }

    public function ageYears(string $userId): ?int
    {
        throw new CapabilityUnavailable('community.identity.student_age_reader.ageYears', 'identity', 'pending:community.identity.student_age_reader.ageYears');
    }
}
