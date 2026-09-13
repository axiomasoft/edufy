<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Domain\Models\School;

final class SchoolEloquentReader implements SchoolReader
{
    public function get(string $schoolId): ?array
    {
        return School::query()->find($schoolId)?->getAttributes();
    }
}
