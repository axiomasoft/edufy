<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\Country;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Country> */
final class CountryFactory extends Factory
{
    protected $model = Country::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->lexify('??')),
            'name' => fake()->country(),
            'is_active' => true,
        ];
    }
}
