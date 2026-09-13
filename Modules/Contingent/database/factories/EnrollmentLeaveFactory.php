<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\EnrollmentLeave;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EnrollmentLeave> */
final class EnrollmentLeaveFactory extends Factory
{
    protected $model = EnrollmentLeave::class;

    public function definition(): array
    {
        return ['enrollment_id' => fake()->uuid(), 'starts_at' => now()->toDateString(), 'created_by' => fake()->uuid()];
    }
}
