<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class SchoolPolicyTooSoftDetector
{
    /** @return list<string> */
    public function policyIds(): array
    {
        OwnerAdmission::require('community.infrastructure.detectors.schoolpolicytoosoftdetector.policyIds');

        return ModelSnapshot::stringList(DB::table('msg_policies as sp')
            ->join('msg_policies as pp', function (JoinClause $join): void {
                $join->on('sp.actor_role', '=', 'pp.actor_role')
                    ->on('sp.target_role', '=', 'pp.target_role')
                    ->whereNull('pp.school_id');
            })
            ->whereNotNull('sp.school_id')
            ->where(function (Builder $query): void {
                $query->where(DB::raw("CASE sp.permission WHEN 'allowed' THEN 0 WHEN 'own_class_only' THEN 1 WHEN 'own_club_only' THEN 2 ELSE 3 END < CASE pp.permission WHEN 'allowed' THEN 0 WHEN 'own_class_only' THEN 1 WHEN 'own_club_only' THEN 2 ELSE 3 END"))
                    ->orWhere(function (Builder $age): void {
                        $age->whereNotNull('sp.min_target_age')
                            ->whereNotNull('pp.min_target_age')
                            ->whereColumn('sp.min_target_age', '<', 'pp.min_target_age');
                    });
            })
            ->orderBy('sp.id')->pluck('sp.id')
            ->all());
    }
}
