<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Detectors;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;
use Messenger\Application\Policies\PlatformPolicyCatalog;
use Messenger\Domain\Enums\MessagePermission;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final readonly class SchoolPolicyTooSoftDetector
{
    /** @return list<string> */
    public function policyIds(): array
    {
        OwnerAdmission::require('community.infrastructure.detectors.schoolpolicytoosoftdetector.policyIds');

        $ids = [];
        foreach (DB::table('msg_policies as sp')
            ->join('msg_policies as pp', function (JoinClause $join): void {
                $join->on('sp.actor_role', '=', 'pp.actor_role')
                    ->on('sp.target_role', '=', 'pp.target_role')
                    ->whereNull('pp.school_id');
            })
            ->whereNotNull('sp.school_id')
            ->orderBy('sp.id')
            ->get([
                'sp.id',
                'sp.permission',
                'pp.permission as platform_permission',
                'sp.min_target_age',
                'pp.min_target_age as platform_min_target_age',
            ]) as $row) {
            if (! is_string($row->id)) {
                throw new LogicException('Expected string identifier.');
            }
            if (! $this->softer($row)) {
                continue;
            }
            $ids[] = $row->id;
        }

        return ModelSnapshot::stringList($ids);
    }

    private function softer(object $row): bool
    {
        $school = is_string($row->permission) ? MessagePermission::tryFrom($row->permission) : null;
        $platform = is_string($row->platform_permission) ? MessagePermission::tryFrom($row->platform_permission) : null;

        if ($school instanceof MessagePermission && $platform instanceof MessagePermission
            && ! PlatformPolicyCatalog::isStricterOrEqual(candidate: $school, floor: $platform)) {
            return true;
        }

        return is_numeric($row->min_target_age) && is_numeric($row->platform_min_target_age)
            && (int) $row->min_target_age < (int) $row->platform_min_target_age;
    }
}
