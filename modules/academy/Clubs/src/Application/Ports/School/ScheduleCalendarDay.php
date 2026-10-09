<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/ScheduleCalendarDay (owner: school); disposition pending:C1.1 (A2.5). */
final readonly class ScheduleCalendarDay
{
    public function __construct(
        public string $type,
        public ?int $weekday,
        public ?int $grade,
        public ?string $classId,
    ) {}

    public function applies(ScheduleAudience $audience): bool
    {
        return ($this->classId === null || $this->classId === ($audience->calendarClassId ?? $audience->classId))
            && ($this->grade === null || $this->grade === $audience->grade);
    }
}
