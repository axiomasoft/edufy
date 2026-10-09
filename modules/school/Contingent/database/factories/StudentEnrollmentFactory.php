<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StudentEnrollment> */
final class StudentEnrollmentFactory extends Factory
{
    protected $model = StudentEnrollment::class;

    public function definition(): array
    {
        return ['student_id' => fake()->uuid(), 'class_id' => fake()->uuid(), 'school_id' => fake()->uuid(), 'enrolled_at' => now()->toDateString(), 'is_active' => true];
    }
}
