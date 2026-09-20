<?php

declare(strict_types=1);

namespace Clubs\Domain\Detectors;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

final readonly class DuplicateSessionDetector
{
    /** @return list<string> */
    public function sessionIds(): array
    {
        $duplicates = DB::table('org_club_sessions')
            ->select(['club_id', 'date', 'starts_at'])
            ->groupBy(['club_id', 'date', 'starts_at'])
            ->havingRaw('COUNT(*) > 1');

        return ModelSnapshot::stringList(DB::table('org_club_sessions as session')
            ->joinSub($duplicates, 'duplicate', function (JoinClause $join): void {
                $join->on('duplicate.club_id', '=', 'session.club_id')
                    ->on('duplicate.date', '=', 'session.date')
                    ->on('duplicate.starts_at', '=', 'session.starts_at');
            })
            ->orderBy('session.id')
            ->pluck('session.id')->all());
    }
}
