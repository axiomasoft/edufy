<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

final readonly class ScheduleAudience
{
    public function __construct(
        public string $subjectId,
        public ?string $classId,
        public ?string $groupId,
        public ?string $teacherId,
        public string $academicYearId,
        public ?int $grade,
        public bool $active,
        public ?string $calendarClassId = null,
    ) {}
}
