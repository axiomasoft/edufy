<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\Country;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Region> */
final class RegionFactory extends Factory
{
    protected $model = Region::class;

    public function definition(): array
    {
        $country = Country::query()->first() ?? Country::factory()->create();

        return [
            'code' => strtoupper(fake()->unique()->lexify('??_??')),
            'name' => fake()->city(),
            'country' => $country->code,
            'country_id' => $country->id,
            'ministry_id' => null,
            'is_active' => true,
        ];
    }

    public function forMinistry(Ministry $ministry): static
    {
        return $this->state(fn (): array => ['ministry_id' => $ministry->id]);
    }
}
