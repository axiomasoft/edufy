<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\SchoolData;
use Clubs\Application\Ports\School\SchoolReader;
use SchoolOrg\Contracts\SchoolReader as OwnerReader;

final readonly class LocalSchoolReader implements SchoolReader
{
    public function __construct(private OwnerReader $reader) {}

    public function get(string $schoolId): ?SchoolData
    {
        $data = $this->reader->get(schoolId: $schoolId);

        return $data === null ? null : new SchoolData(
            id: $data->id, timezone: $data->timezone, isActive: $data->isActive, countryId: $data->countryId, regionId: $data->regionId,
        );
    }
}
