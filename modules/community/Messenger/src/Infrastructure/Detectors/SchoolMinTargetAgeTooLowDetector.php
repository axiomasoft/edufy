<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class SchoolMinTargetAgeTooLowDetector
{
    /** @return list<string> */
    public function policyIds(): array
    {
        OwnerAdmission::require('community.infrastructure.detectors.schoolmintargetagetoolowdetector.policyIds');

        return ModelSnapshot::stringList(DB::table('msg_policies as sp')
            ->join('msg_policies as pp', function (JoinClause $join): void {
                $join->on('sp.actor_role', '=', 'pp.actor_role')
                    ->on('sp.target_role', '=', 'pp.target_role')
                    ->whereNull('pp.school_id');
            })
            ->whereNotNull('sp.school_id')
            ->whereNotNull('sp.min_target_age')
            ->whereNotNull('pp.min_target_age')
            ->whereColumn('sp.min_target_age', '<', 'pp.min_target_age')
            ->orderBy('sp.id')->pluck('sp.id')
            ->all());
    }
}
