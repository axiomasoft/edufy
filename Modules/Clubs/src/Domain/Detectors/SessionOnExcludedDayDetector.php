<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class SessionOnExcludedDayDetector
{
    private const FOLLOW_SCHOOL_CALENDAR_SQL = <<<'SQL'
COALESCE(
    (
        SELECT school_setting.value
        FROM set_values AS school_setting
        WHERE school_setting.definition_key = 'clubs.follow_school_calendar'
          AND school_setting.scope_id = session.school_id
        LIMIT 1
    ),
    (
        SELECT platform_default.default_value
        FROM set_definitions AS platform_default
        WHERE platform_default.key = 'clubs.follow_school_calendar'
        LIMIT 1
    )
)::jsonb = 'true'::jsonb
SQL;

    /** @return list<string> */
    public function sessionIds(): array
    {
        return ModelSnapshot::stringList(DB::table('org_club_sessions as session')
            ->join('org_clubs as club', 'club.id', '=', 'session.club_id')
            ->join('org_calendar_days as calendar_day', function (JoinClause $join): void {
                $join->on('calendar_day.school_id', '=', 'session.school_id')
                    ->on('calendar_day.date', '=', 'session.date')
                    ->whereNull('calendar_day.grade')
                    ->whereNull('calendar_day.class_id')
                    ->whereIn('calendar_day.day_type', ['holiday', 'vacation']);
            })
            ->whereNotNull('session.school_id')
            ->whereRaw(self::FOLLOW_SCHOOL_CALENDAR_SQL)
            ->orderBy('session.id')
            ->pluck('session.id')->all());
    }
}
