<?php

declare(strict_types=1);

namespace Clubs\Application\Schedule;

use Clubs\Domain\Models\ClubSchedule;

final class ScheduleOverlapPredicate
{
    public function exists(string $clubId, int $weekday, string $startsAt, string $endsAt, string $validFrom, ?string $validTo, ?string $exceptId = null): bool
    {
        $overlaps = fn () => ClubSchedule::query()
            ->where(column: 'club_id', operator: '=', value: $clubId)
            ->where(column: 'weekday', operator: '=', value: $weekday)
            ->when($exceptId !== null, fn ($query) => $query->where(column: 'id', operator: '!=', value: $exceptId))
            ->where(column: 'starts_at', operator: '<', value: $endsAt)
            ->where(column: 'ends_at', operator: '>', value: $startsAt)
            ->where(column: 'valid_from', operator: '<', value: $validTo ?? '9999-12-31')
            ->where(column: 'valid_to', operator: '>', value: $validFrom);

        return ClubSchedule::query()
            ->where(column: 'club_id', operator: '=', value: $clubId)
            ->where(column: 'weekday', operator: '=', value: $weekday)
            ->when($exceptId !== null, fn ($query) => $query->where(column: 'id', operator: '!=', value: $exceptId))
            ->where(column: 'starts_at', operator: '<', value: $endsAt)
            ->where(column: 'ends_at', operator: '>', value: $startsAt)
            ->where(column: 'valid_from', operator: '<', value: $validTo ?? '9999-12-31')
            ->whereNull('valid_to')
            ->exists() || $overlaps()->exists();
    }
}
