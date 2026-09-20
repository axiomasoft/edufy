<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\Ministry;
use Government\Domain\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Ministry> */
final class MinistryFactory extends Factory
{
    protected $model = Ministry::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company().' Ministry',
            'region_id' => Region::factory(),
            'code' => strtoupper(fake()->unique()->lexify('MIN_???')),
            'is_active' => true,
        ];
    }

    public function federal(): static
    {
        return $this->state(fn (): array => ['region_id' => null]);
    }
}
