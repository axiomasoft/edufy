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
        $ids = [];
        foreach ($this->validityConstraints() as $constrain) {
            $ids = [
                ...$ids,
                ...$this->overlappingSide(column: 'left_row.id', constrain: $constrain),
                ...$this->overlappingSide(column: 'right_row.id', constrain: $constrain),
            ];
        }
        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * @param  callable(JoinClause): void  $constrain
     * @return list<string>
     */
    private function overlappingSide(string $column, callable $constrain): array
    {
        return ModelSnapshot::stringList(
            DB::table('org_club_schedules as left_row')
                ->join('org_club_schedules as right_row', function (JoinClause $join) use ($constrain): void {
                    $join->on('left_row.club_id', '=', 'right_row.club_id')
                        ->on('left_row.weekday', '=', 'right_row.weekday')
                        ->whereColumn('left_row.id', '<', 'right_row.id')
                        ->whereColumn('left_row.starts_at', '<', 'right_row.ends_at')
                        ->whereColumn('left_row.ends_at', '>', 'right_row.starts_at');
                    $constrain($join);
                })
                ->orderBy($column)
                ->pluck($column)
                ->all()
        );
    }

    /**
     * @return list<callable(JoinClause): void>
     */
    private function validityConstraints(): array
    {
        return [
            function (JoinClause $join): void {
                $join->whereNotNull('left_row.valid_to')
                    ->whereNotNull('right_row.valid_to')
                    ->whereColumn('left_row.valid_from', '<', 'right_row.valid_to')
                    ->whereColumn('left_row.valid_to', '>', 'right_row.valid_from');
            },
            function (JoinClause $join): void {
                $join->whereNotNull('left_row.valid_to')
                    ->whereNull('right_row.valid_to')
                    ->whereColumn('left_row.valid_to', '>', 'right_row.valid_from');
            },
            function (JoinClause $join): void {
                $join->whereNull('left_row.valid_to')
                    ->whereNotNull('right_row.valid_to')
                    ->whereColumn('left_row.valid_from', '<', 'right_row.valid_to');
            },
            function (JoinClause $join): void {
                $join->whereNull('left_row.valid_to')
                    ->whereNull('right_row.valid_to');
            },
        ];
    }
}
