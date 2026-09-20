<?php

declare(strict_types=1);

namespace Timetable\Contracts;

interface ScheduleSlots
{
    /**
     * @param  list<string>  $periodIds
     * @param  list<string>  $entryIds
     */
    public function assertAvailable(array $periodIds, array $entryIds): void;
}
