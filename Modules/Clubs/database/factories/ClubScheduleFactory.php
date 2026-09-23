<?php

declare(strict_types=1);

namespace Clubs\Database\Factories;

use Clubs\Domain\Models\ClubSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClubSchedule> */
final class ClubScheduleFactory extends Factory
{
    protected $model = ClubSchedule::class;

    public function definition(): array
    {
        return ['weekday' => 1, 'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'valid_from' => now()->toDateString()];
    }
}
