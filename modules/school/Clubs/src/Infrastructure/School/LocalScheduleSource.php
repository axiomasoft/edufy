<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\ScheduleAudience;
use Clubs\Application\Ports\School\ScheduleCalendarDay;
use Clubs\Application\Ports\School\ScheduleSource;
use SchoolOrg\Contracts\ScheduleAudience as OwnerAudience;
use SchoolOrg\Contracts\ScheduleCalendarDay as OwnerCalendarDay;
use SchoolOrg\Contracts\ScheduleSource as OwnerSource;

final readonly class LocalScheduleSource implements ScheduleSource
{
    public function __construct(private OwnerSource $source) {}

    public function activeSchoolIds(?string $afterId = null, int $limit = 100): array
    {
        return $this->source->activeSchoolIds(afterId: $afterId, limit: $limit);
    }

    public function audiences(array $subjectIds): array
    {
        return array_map(static fn (OwnerAudience $data): ScheduleAudience => new ScheduleAudience(
            subjectId: $data->subjectId, classId: $data->classId, groupId: $data->groupId, teacherId: $data->teacherId,
            academicYearId: $data->academicYearId, grade: $data->grade, active: $data->active, calendarClassId: $data->calendarClassId,
        ), $this->source->audiences(subjectIds: $subjectIds));
    }

    public function calendar(string $date): array
    {
        return array_map(static fn (OwnerCalendarDay $data): ScheduleCalendarDay => new ScheduleCalendarDay(
            type: $data->type, weekday: $data->weekday, grade: $data->grade, classId: $data->classId,
        ), $this->source->calendar(date: $date));
    }

    public function assertRooms(array $roomIds): void
    {
        $this->source->assertRooms(roomIds: $roomIds);
    }

    public function termStartsOn(ScheduleAudience $audience, string $date): string
    {
        return $this->source->termStartsOn(audience: new OwnerAudience(
            subjectId: $audience->subjectId, classId: $audience->classId, groupId: $audience->groupId, teacherId: $audience->teacherId,
            academicYearId: $audience->academicYearId, grade: $audience->grade, active: $audience->active, calendarClassId: $audience->calendarClassId,
        ), date: $date);
    }
}
