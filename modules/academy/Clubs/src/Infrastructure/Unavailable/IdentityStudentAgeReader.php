<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\Identity\AgeBand;
use Clubs\Application\Ports\Identity\StudentAgeReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: identity capability is not available in the academy service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityStudentAgeReader implements StudentAgeReader
{
    public function isMinor(string $studentId): ?bool
    {
        throw new CapabilityUnavailable('academy.identity.student_age_reader.isMinor', 'identity', 'pending:B2.1');
    }

    public function ageBand(string $userId): AgeBand
    {
        throw new CapabilityUnavailable('academy.identity.student_age_reader.ageBand', 'identity', 'pending:B2.1');
    }

    public function ageYears(string $userId): ?int
    {
        throw new CapabilityUnavailable('academy.identity.student_age_reader.ageYears', 'identity', 'pending:B2.1');
    }
}
