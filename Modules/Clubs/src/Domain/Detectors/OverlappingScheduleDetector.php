<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class OverlappingScheduleDetector
{
    /** @return list<string> */
    public function scheduleIds(): array
    {
        return ModelSnapshot::stringList(
            DB::table('org_club_schedules as left_row')
                ->join('org_club_schedules as right_row', function (JoinClause $join): void {
                    $join->on('left_row.club_id', '=', 'right_row.club_id')
                        ->on('left_row.weekday', '=', 'right_row.weekday')
                        ->whereColumn('left_row.id', '<', 'right_row.id')
                        ->whereColumn('left_row.starts_at', '<', 'right_row.ends_at')
                        ->whereColumn('left_row.ends_at', '>', 'right_row.starts_at')
                        ->whereRaw("left_row.valid_from < COALESCE(right_row.valid_to, DATE '9999-12-31')")
                        ->whereRaw("COALESCE(left_row.valid_to, DATE '9999-12-31') > right_row.valid_from");
                })
                ->orderBy('left_row.id')
                ->pluck('left_row.id')
                ->merge(
                    DB::table('org_club_schedules as left_row')
                        ->join('org_club_schedules as right_row', function (JoinClause $join): void {
                            $join->on('left_row.club_id', '=', 'right_row.club_id')
                                ->on('left_row.weekday', '=', 'right_row.weekday')
                                ->whereColumn('left_row.id', '<', 'right_row.id')
                                ->whereColumn('left_row.starts_at', '<', 'right_row.ends_at')
                                ->whereColumn('left_row.ends_at', '>', 'right_row.starts_at')
                                ->whereRaw("left_row.valid_from < COALESCE(right_row.valid_to, DATE '9999-12-31')")
                                ->whereRaw("COALESCE(left_row.valid_to, DATE '9999-12-31') > right_row.valid_from");
                        })
                        ->orderBy('right_row.id')
                        ->pluck('right_row.id')
                )
                ->unique()
                ->sort()
                ->values()
                ->all()
        );
    }
}
