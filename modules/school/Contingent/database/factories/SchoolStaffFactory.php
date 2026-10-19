<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\SchoolStaff;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SchoolStaff> */
final class SchoolStaffFactory extends Factory
{
    protected $model = SchoolStaff::class;

    public function definition(): array
    {
        return ['user_id' => fake()->uuid(), 'school_id' => fake()->uuid(), 'position' => 'Teacher', 'hired_at' => now()->toDateString(), 'is_active' => true];
    }
}
