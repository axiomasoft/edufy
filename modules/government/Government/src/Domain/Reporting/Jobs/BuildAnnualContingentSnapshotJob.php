<?php

declare(strict_types=1);

namespace Government\Domain\Reporting\Jobs;

use Government\Domain\Reporting\Services\ContingentSnapshotBuilder;
use Government\Domain\Showcase\Services\JurisdictionFilter;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Support\Facades\DB;

final readonly class BuildAnnualContingentSnapshotJob
{
    public function __construct(
        private ContingentSnapshotBuilder|\Closure|null $builder = null,
        private JurisdictionFilter|\Closure|null $jurisdiction = null,
    ) {
        GovernmentAdmission::require('government.school.contingent_projection');
    }

    public function handle(string $snapshotDate): int
    {
        GovernmentAdmission::require('government.school.contingent_projection');
        $schoolIds = DB::table('org_school_ministry_history')
            ->select('school_id')
            ->distinct()
            ->pluck('school_id');

        $built = 0;
        foreach ($schoolIds as $schoolId) {
            if (! is_string($schoolId) || $schoolId === '') {
                continue;
            }
            $pairs = $this->jurisdiction()->jurisdictionPairsForSchoolOn(schoolId: $schoolId, date: $snapshotDate);
            if ($pairs === []) {
                continue;
            }

            $this->builder()->buildAnnual(
                schoolId: $schoolId,
                snapshotDate: $snapshotDate,
                ministryId: $pairs[0]['ministry_id'],
            );
            $built++;
        }

        return $built;
    }

    private function builder(): ContingentSnapshotBuilder
    {
        return GovernmentAdmission::resolve($this->builder, ContingentSnapshotBuilder::class);
    }

    private function jurisdiction(): JurisdictionFilter
    {
        return GovernmentAdmission::resolve($this->jurisdiction, JurisdictionFilter::class);
    }
}
