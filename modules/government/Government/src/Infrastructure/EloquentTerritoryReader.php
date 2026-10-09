<?php

declare(strict_types=1);

namespace Government\Infrastructure;

use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use SchoolOrg\Contracts\TerritoryReader;
use SchoolOrg\Contracts\TerritorySelection;

final class EloquentTerritoryReader implements TerritoryReader
{
    public function activePair(string $countryCode, string $regionCode): ?TerritorySelection
    {
        $country = Country::query()->where('code', $countryCode)->where('is_active', true)->first();
        if ($country === null) {
            return null;
        }

        $region = Region::query()->where('code', $regionCode)
            ->where('country_id', $country->id)->where('is_active', true)->first();
        if ($region === null) {
            return null;
        }

        return new TerritorySelection(
            countryId: $country->id,
            regionId: $region->id,
            countryCode: $country->code,
            regionCode: $region->code,
        );
    }
}
