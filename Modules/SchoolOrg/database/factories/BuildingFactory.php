<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\Building;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Building> */
final class BuildingFactory extends Factory
{
    protected $model = Building::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'name' => fake()->word(), 'address' => fake()->address(), 'is_active' => true];
    }
}
