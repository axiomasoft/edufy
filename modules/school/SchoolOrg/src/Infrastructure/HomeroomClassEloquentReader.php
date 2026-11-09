<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use SchoolOrg\Contracts\HomeroomClassReader;
use SchoolOrg\Contracts\HomeroomClassRevisionReader;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class HomeroomClassEloquentReader implements HomeroomClassReader, HomeroomClassRevisionReader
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

    /** @param  list<string>  $staffIds */
    public function latestUpdateForStaff(array $staffIds): ?CarbonImmutable
    {
        $latest = SchoolClass::query()->whereIn(column: 'homeroom_staff_id', values: $staffIds)->max('updated_at');

        return $latest === null ? null : CarbonImmutable::parse((string) $latest);
    }
}
