<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Domain\Models\School;

final readonly class SchoolMinistryDenormEloquentWriter implements SchoolMinistryDenormWriter
{
    public function applyJurisdiction(string $schoolId, string $ministryId, int $revision): bool
    {
        // One conditional UPDATE: concurrent or stale deliveries cannot move the projection backwards.
        return School::query()->whereKey($schoolId)->where('ministry_revision', '<', $revision)
            ->update(['ministry_id' => $ministryId, 'ministry_revision' => $revision]) === 1;
    }
}
