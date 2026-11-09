<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\Identity;

use Clubs\Application\Ports\Identity\StudentAgeReader;

/** Age facts only (identity.principal.resolve); the birth date never leaves identity. */
final readonly class HttpStudentAgeReader implements StudentAgeReader
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function isMinor(string $studentId): ?bool
    {
        return $this->principals->one($studentId, 'student_age_reader.is_minor')['age']['minor'];
    }
}
