<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Actions;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ministry\GovernmentEvents;
use Government\Domain\Ministry\Services\SchoolJurisdictionService;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Support\Facades\DB;

final readonly class ChangeSchoolJurisdiction
{
    public function __construct(
        private SchoolJurisdictionService|\Closure|null $jurisdiction = null,
        private GovernmentEvents|\Closure|null $events = null,
    ) {
        RuntimeOwnerAdmission::requireFor('government.jurisdiction.change', null);
    }

    public function execute(
        string $schoolId,
        string $newMinistryId,
        string $actorId,
        ?string $effectiveFrom = null,
        ?string $reason = null,
    ): SchoolMinistryHistory {
        RuntimeOwnerAdmission::requireFor('government.jurisdiction.change', null);

        return DB::transaction(function () use ($schoolId, $newMinistryId, $actorId, $effectiveFrom, $reason): SchoolMinistryHistory {
            $jurisdiction = RuntimeOwnerAdmission::resolveCollaborator($this->jurisdiction, SchoolJurisdictionService::class);
            $history = $jurisdiction->transfer(
                schoolId: $schoolId,
                newMinistryId: $newMinistryId,
                actorId: $actorId,
                effectiveFrom: $effectiveFrom,
                reason: $reason,
            );

            RuntimeOwnerAdmission::resolveCollaborator($this->events, GovernmentEvents::class)->schoolJurisdictionChanged(
                schoolId: $schoolId,
                ministryId: $newMinistryId,
                historyId: $history->id,
                actorId: $actorId,
                revision: $jurisdiction->revision($schoolId),
                validFrom: $history->valid_from->toDateString(),
            );

            return $history;
        });
    }
}
