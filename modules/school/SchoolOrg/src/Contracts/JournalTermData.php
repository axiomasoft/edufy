<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

final readonly class JournalTermData
{
    public function __construct(
        public string $id,
        public string $schoolId,
        public string $academicYearId,
        public string $startsOn,
        public string $endsOn,
        public ?int $gradeFrom,
        public ?int $gradeTo,
    ) {}
}
