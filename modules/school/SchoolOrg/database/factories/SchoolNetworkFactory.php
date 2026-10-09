<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\SchoolNetwork;

/** @extends Factory<SchoolNetwork> */
final class SchoolNetworkFactory extends Factory
{
    protected $model = SchoolNetwork::class;

    public function definition(): array
    {
        return ['code' => fake()->unique()->slug(2), 'name' => fake()->company(), 'is_active' => true];
    }
}
