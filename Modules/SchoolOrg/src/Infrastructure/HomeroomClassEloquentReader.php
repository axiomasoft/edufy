<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\HomeroomClassReader;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class HomeroomClassEloquentReader implements HomeroomClassReader
{
    public function forStaff(array $staffIds): array
    {
        return SchoolClass::query()->whereIn(column: 'homeroom_staff_id', values: $staffIds)->pluck('id')->all();
    }
}
