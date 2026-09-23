<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\SchoolEnrollment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SchoolEnrollment> */
final class SchoolEnrollmentFactory extends Factory
{
    protected $model = SchoolEnrollment::class;

    public function definition(): array
    {
        return ['student_id' => fake()->uuid(), 'school_id' => fake()->uuid(), 'status' => 'active', 'education_form' => 'full_time', 'entry_basis' => 'initial', 'enrolled_at' => now()->toDateString()];
    }
}
