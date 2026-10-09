<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

final readonly class SchoolClassData
{
    public function __construct(
        public string $id,
        public string $schoolId,
        public string $academicYearId,
        public int $grade,
        public bool $isActive,
    ) {}
}
