<?php

declare(strict_types=1);

namespace Government\Application\Ministry;

use DateTimeInterface;
use Government\Contracts\MinistryJurisdiction;
use Government\Contracts\MinistrySeeLevel;
use Government\Contracts\MinistryVisibilityTarget;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Support\Carbon;
use Override;

final readonly class MinistryJurisdictionEvaluator implements MinistryJurisdiction
{
    #[Override]
    public function isSchoolUnderMinistry(
        string $ministryId,
        string $schoolId,
        ?DateTimeInterface $on = null,
    ): bool {
        $date = Carbon::instance($on ?? now())->toDateString();

        $base = SchoolMinistryHistory::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'ministry_id', operator: '=', value: $ministryId)
            ->where(column: 'valid_from', operator: '<=', value: $date);

        if ((clone $base)->whereNull('valid_to')->exists()) {
            return true;
        }

        return (clone $base)->where(column: 'valid_to', operator: '>', value: $date)->exists();
    }

    #[Override]
    public function seeLevel(
        MinistryVisibilityTarget $target,
        bool $schoolInJurisdiction,
    ): MinistrySeeLevel {
        return match ($target) {
            MinistryVisibilityTarget::Student,
            MinistryVisibilityTarget::Teacher,
            MinistryVisibilityTarget::Parent,
            MinistryVisibilityTarget::TutoringContour => MinistrySeeLevel::None,
            MinistryVisibilityTarget::SchoolOutsideJurisdiction => MinistrySeeLevel::None,
            MinistryVisibilityTarget::SchoolAdministration => $schoolInJurisdiction
                ? MinistrySeeLevel::Directory
                : MinistrySeeLevel::None,
            MinistryVisibilityTarget::SchoolOrganization => $schoolInJurisdiction
                ? MinistrySeeLevel::Dashboard
                : MinistrySeeLevel::None,
        };
    }
}
