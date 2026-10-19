<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolClassData (owner: school); owning school protocol unavailable. */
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
