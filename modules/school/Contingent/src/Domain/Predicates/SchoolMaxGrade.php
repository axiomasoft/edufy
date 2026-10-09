<?php

declare(strict_types=1);

namespace Contingent\Domain\Predicates;

use SchoolOrg\Contracts\SchoolClassReader;

final readonly class SchoolMaxGrade
{
    public function __construct(private SchoolClassReader $classes) {}

    public function forSchool(string $schoolId): ?int
    {
        return $this->classes->maxActiveGrade(schoolId: $schoolId);
    }
}
