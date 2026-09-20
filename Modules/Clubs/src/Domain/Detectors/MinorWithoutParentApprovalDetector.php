<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class MinorWithoutParentApprovalDetector
{
    private const PARENT_APPROVAL_ENABLED_SQL = <<<'SQL'
COALESCE(
    (
        SELECT school_setting.value
        FROM set_values AS school_setting
        WHERE school_setting.definition_key = 'clubs.enrollment_parent_approval'
          AND school_setting.scope_id = COALESCE(membership.school_id, club.school_id)
        LIMIT 1
    ),
    (
        SELECT platform_default.default_value
        FROM set_definitions AS platform_default
        WHERE platform_default.key = 'clubs.enrollment_parent_approval'
        LIMIT 1
    )
)::jsonb = 'true'::jsonb
SQL;

    /** @return list<string> */
    public function memberIds(): array
    {
        return ModelSnapshot::stringList(DB::table('org_club_members as membership')
            ->join('org_clubs as club', 'club.id', '=', 'membership.club_id')
            ->join('users as student', 'student.id', '=', 'membership.student_id')
            ->where('membership.status', 'active')
            ->whereNull('membership.parent_approved_at')
            ->where(function (Builder $query): void {
                $query->whereNull('student.birth_date')
                    ->orWhereRaw("student.birth_date > CURRENT_DATE - INTERVAL '18 years'");
            })
            ->whereRaw(self::PARENT_APPROVAL_ENABLED_SQL)
            ->orderBy('membership.id')
            ->pluck('membership.id')->all());
    }
}
