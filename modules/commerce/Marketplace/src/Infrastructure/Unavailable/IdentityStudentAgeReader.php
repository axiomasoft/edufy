<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\AgeBand;
use Marketplace\Application\Ports\Identity\StudentAgeReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityStudentAgeReader implements StudentAgeReader
{
    public function isMinor(string $studentId): ?bool
    {
        throw new CapabilityUnavailable('commerce.identity.student_age_reader.isMinor', 'identity', 'pending:commerce.identity.student_age_reader.isMinor');
    }

    public function ageBand(string $userId): AgeBand
    {
        throw new CapabilityUnavailable('commerce.identity.student_age_reader.ageBand', 'identity', 'pending:commerce.identity.student_age_reader.ageBand');
    }

    public function ageYears(string $userId): ?int
    {
        throw new CapabilityUnavailable('commerce.identity.student_age_reader.ageYears', 'identity', 'pending:commerce.identity.student_age_reader.ageYears');
    }
}
