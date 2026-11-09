<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/ScheduleSource (owner: school); delegated locally inside cell school. */
interface ScheduleSource
{
    /** @return list<string> */
    public function activeSchoolIds(?string $afterId = null, int $limit = 100): array;

    /**
     * @param  list<string>  $subjectIds
     * @return array<string, ScheduleAudience>
     */
    public function audiences(array $subjectIds): array;

    /** @return list<ScheduleCalendarDay> */
    public function calendar(string $date): array;

    /** @param list<string> $roomIds */
    public function assertRooms(array $roomIds): void;

    public function termStartsOn(ScheduleAudience $audience, string $date): string;
}
