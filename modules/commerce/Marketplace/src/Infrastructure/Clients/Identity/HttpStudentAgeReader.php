<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Identity;

use Marketplace\Application\Ports\Identity\StudentAgeReader;

/** Age facts only (identity.principal.resolve); the birth date never leaves identity. */
final readonly class HttpStudentAgeReader implements StudentAgeReader
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function isMinor(string $studentId): ?bool
    {
        return $this->principals->one($studentId, 'student_age_reader.is_minor')['age']['minor'];
    }

    public function ageYears(string $userId): ?int
    {
        return $this->principals->one($userId, 'student_age_reader.age_years')['age']['years'];
    }
}
