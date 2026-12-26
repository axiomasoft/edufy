<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Services;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Domain\Models\SchoolMinistryHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class SchoolJurisdictionService
{
    public function __construct()
    {
        RuntimeOwnerAdmission::requireFor('government.jurisdiction.change', null);
    }

    public function transfer(
        string $schoolId,
        string $newMinistryId,
        string $actorId,
        ?string $effectiveFrom = null,
        ?string $reason = null,
    ): SchoolMinistryHistory {
        RuntimeOwnerAdmission::requireFor('government.jurisdiction.change', null);
        $effectiveFrom ??= Carbon::now()->toDateString();

        return DB::transaction(function () use ($schoolId, $newMinistryId, $actorId, $effectiveFrom, $reason): SchoolMinistryHistory {
            // Serialize before the history read, including when no open row exists yet.
            app(JurisdictionAuthority::class)->lockForMutation();
            $open = SchoolMinistryHistory::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->whereNull('valid_to')
                ->lockForUpdate()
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

            return $history;
        });
    }

    /** Legacy school-scoped row count for v1 consumers; not the global authority cursor. */
    public function revision(string $schoolId): int
    {
        return SchoolMinistryHistory::query()->where(column: 'school_id', operator: '=', value: $schoolId)->count();
    }
}
