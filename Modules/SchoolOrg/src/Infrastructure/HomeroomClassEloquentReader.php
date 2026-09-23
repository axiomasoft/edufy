<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Platform\Domain\Models\ModelSnapshot;
use SchoolOrg\Contracts\HomeroomClassReader;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class HomeroomClassEloquentReader implements HomeroomClassReader
{
    /**
     * @param  list<string>  $staffIds
     * @return list<string>
     */
    public function forStaff(array $staffIds): array
    {
        return ModelSnapshot::stringList(
            SchoolClass::query()->whereIn(column: 'homeroom_staff_id', values: $staffIds)->pluck('id')->all(),
        );
    }
}
