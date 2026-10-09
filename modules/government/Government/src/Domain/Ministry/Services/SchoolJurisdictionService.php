<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Services;

use Government\Application\Ports\School\SchoolMinistryDenormWriter;
use Government\Domain\Models\SchoolMinistryHistory;
use Government\Infrastructure\Composition\GovernmentAdmission;
use Illuminate\Support\Carbon;

final readonly class SchoolJurisdictionService
{
    public function __construct(private SchoolMinistryDenormWriter|\Closure|null $schools = null)
    {
        GovernmentAdmission::require('government.jurisdiction.change');
    }

    public function transfer(
        string $schoolId,
        string $newMinistryId,
        string $actorId,
        ?string $effectiveFrom = null,
        ?string $reason = null,
    ): SchoolMinistryHistory {
        GovernmentAdmission::require('government.jurisdiction.change');
        $effectiveFrom ??= Carbon::now()->toDateString();

        $open = SchoolMinistryHistory::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->whereNull('valid_to')
            ->first();

        if ($open !== null) {
            $open->update(['valid_to' => $effectiveFrom]);
        }

        $history = SchoolMinistryHistory::query()->create([
            'school_id' => $schoolId,
            'ministry_id' => $newMinistryId,
            'valid_from' => $effectiveFrom,
            'valid_to' => null,
            'reason' => $reason,
            'created_by' => $actorId,
        ]);

        $this->schools->updateMinistry(schoolId: $schoolId, ministryId: $newMinistryId);

        return $history;
    }
}
