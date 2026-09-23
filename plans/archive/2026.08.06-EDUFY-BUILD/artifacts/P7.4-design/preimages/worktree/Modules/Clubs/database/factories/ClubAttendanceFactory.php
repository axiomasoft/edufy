<?php

declare(strict_types=1);

namespace Clubs\Database\Factories;

use Clubs\Domain\Models\ClubAttendance;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClubAttendance> */
final class ClubAttendanceFactory extends Factory
{
    protected $model = ClubAttendance::class;

    public function definition(): array
    {
        return ['status' => 'present'];
    }
}
