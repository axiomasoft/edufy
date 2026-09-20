<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

final readonly class JournalSubjectData
{
    public function __construct(
        public string $schoolId,
        public ?string $classId,
        public ?string $groupId,
        public ?string $teacherId,
        public ?string $scaleId,
        public string $academicYearId,
        public string $disciplineId,
        public ?int $grade,
    ) {}
}
