<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\SchoolData;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Domain\Models\School;

final class SchoolEloquentReader implements SchoolReader
{
    public function get(string $schoolId): ?SchoolData
    {
        $school = School::query()->find($schoolId);
        if ($school === null) {
            return null;
        }

        return new SchoolData(
            id: $school->id,
            timezone: (string) $school->timezone,
            isActive: (bool) $school->is_active,
            countryId: $school->country_id,
            regionId: $school->region_id,
        );
    }
}
