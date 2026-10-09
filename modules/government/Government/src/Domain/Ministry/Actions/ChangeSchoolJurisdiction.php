<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Actions;

use Government\Application\Ministry\GovernmentEvents;
use Government\Domain\Ministry\Services\SchoolJurisdictionService;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Support\Facades\DB;

final readonly class ChangeSchoolJurisdiction
{
    public function __construct(
        private SchoolJurisdictionService|\Closure|null $jurisdiction = null,
        private GovernmentEvents|\Closure|null $events = null,
    ) {
        GovernmentAdmission::require('government.jurisdiction.change');
    }

    public function execute(
        string $schoolId,
        string $newMinistryId,
        string $actorId,
        ?string $effectiveFrom = null,
        ?string $reason = null,
    ): SchoolMinistryHistory {
        GovernmentAdmission::require('government.jurisdiction.change');

        return DB::transaction(function () use ($schoolId, $newMinistryId, $actorId, $effectiveFrom, $reason): SchoolMinistryHistory {
            $history = $this->jurisdiction->transfer(
                schoolId: $schoolId,
                newMinistryId: $newMinistryId,
                actorId: $actorId,
                effectiveFrom: $effectiveFrom,
                reason: $reason,
            );

            $this->events->schoolJurisdictionChanged(
                schoolId: $schoolId,
                ministryId: $newMinistryId,
                historyId: $history->id,
                actorId: $actorId,
            );

            return $history;
        });
    }
}
