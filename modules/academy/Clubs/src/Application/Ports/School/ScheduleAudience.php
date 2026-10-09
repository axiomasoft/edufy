<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/ScheduleAudience (owner: school); disposition pending:C1.1 (A2.5). */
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
