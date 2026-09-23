<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EnrollmentLeave> */
final class EnrollmentLeaveFactory extends Factory
{
    protected $model = EnrollmentLeave::class;

    public function definition(): array
    {
        return ['school_id' => /** @param array{enrollment_id: string} $attributes */ fn (array $attributes): string => SchoolEnrollment::query()->whereKey($attributes['enrollment_id'])->firstOrFail()->school_id, 'enrollment_id' => fake()->uuid(), 'starts_at' => now()->toDateString(), 'created_by' => fake()->uuid()];
    }
}
