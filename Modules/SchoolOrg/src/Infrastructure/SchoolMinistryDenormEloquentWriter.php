<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\SchoolMinistryDenormWriter;
use SchoolOrg\Domain\Models\School;

final readonly class SchoolMinistryDenormEloquentWriter implements SchoolMinistryDenormWriter
{
    public function updateMinistry(string $schoolId, string $ministryId): void
    {
        School::query()->whereKey($schoolId)->update(['ministry_id' => $ministryId]);
    }
}
