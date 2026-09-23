<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class DoubleActiveMembershipDetector
{
    /** @return list<string> */
    public function ids(): array
    {
        $duplicates = DB::table('org_club_members')
            ->select(['club_id', 'student_id'])
            ->whereIn('status', ['pending', 'active'])
            ->groupBy(['club_id', 'student_id'])
            ->havingRaw('COUNT(*) > 1');

        return ModelSnapshot::stringList(DB::table('org_club_members as membership')
            ->joinSub($duplicates, 'duplicate', function (JoinClause $join): void {
                $join->on('duplicate.club_id', '=', 'membership.club_id')
                    ->on('duplicate.student_id', '=', 'membership.student_id');
            })
            ->whereIn('membership.status', ['pending', 'active'])
            ->orderBy('membership.id')
            ->pluck('membership.id')->all());
    }
}
