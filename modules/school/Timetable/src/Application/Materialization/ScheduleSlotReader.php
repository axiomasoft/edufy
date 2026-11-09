<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use LogicException;
use Timetable\Contracts\ScheduleSlots;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

final readonly class ScheduleSlotReader implements ScheduleSlots
{
    /**
     * @param  list<string>  $periodIds
     * @param  list<string>  $entryIds
     */
    public function assertAvailable(array $periodIds, array $entryIds): void
    {
        $periodIds = array_values(array_unique($periodIds));
        $entryIds = array_values(array_unique($entryIds));
        if (Period::query()->whereIn('id', $periodIds)->count() !== count($periodIds)
            || TimetableEntry::query()->whereIn('id', $entryIds)->count() !== count($entryIds)) {
            throw new LogicException('Слот/запись сетки должны принадлежать текущей школе.');
        }
    }
}
