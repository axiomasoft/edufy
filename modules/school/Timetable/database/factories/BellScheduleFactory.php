<?php

declare(strict_types=1);

namespace Timetable\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\School;
use Timetable\Domain\Models\BellSchedule;

/** @extends Factory<BellSchedule> */
final class BellScheduleFactory extends Factory
{
    protected $model = BellSchedule::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'name' => fake()->words(asText: true), 'is_default' => false, 'is_active' => true];
    }
}
