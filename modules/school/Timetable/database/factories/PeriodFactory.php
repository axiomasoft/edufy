<?php

declare(strict_types=1);

namespace Timetable\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

/** @extends Factory<Period> */
final class PeriodFactory extends Factory
{
    protected $model = Period::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'bell_schedule_id' => BellSchedule::factory(), 'number' => fake()->unique()->numberBetween(int1: 1, int2: 12), 'name' => null, 'starts_at' => '09:00:00', 'ends_at' => '09:45:00'];
    }
}
