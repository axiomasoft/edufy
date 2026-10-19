<?php

declare(strict_types=1);

namespace Government\Database\Seeders;

use Government\Domain\Models\Country;
use Government\Domain\Models\Region;
use Illuminate\Database\Seeder;
use RuntimeException;

final class TerritoryReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $country = Country::query()->firstOrCreate(
            attributes: ['code' => 'RU'],
            values: ['name' => 'Россия', 'is_active' => true],
        );
        $region = Region::query()->firstOrCreate(
            attributes: ['code' => 'RU-MOW'],
            values: ['name' => 'Москва', 'country_id' => $country->id, 'is_active' => true],
        );

        if ($region->country_id !== $country->id) {
            throw new RuntimeException('Reference region RU-MOW already belongs to a different country.');
        }
    }
}
