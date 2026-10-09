<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolClassData (owner: school); disposition pending:C1.1 (A2.5). */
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
