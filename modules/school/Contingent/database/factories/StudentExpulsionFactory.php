<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\StudentExpulsion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StudentExpulsion> */
final class StudentExpulsionFactory extends Factory
{
    protected $model = StudentExpulsion::class;

    public function definition(): array
    {
        return ['school_id' => (string) Str::uuid(), 'status' => 'requested', 'student_id' => (string) Str::uuid(), 'enrollment_id' => (string) Str::uuid(), 'initiated_by' => (string) Str::uuid(), 'basis_hint' => 'parent_decision', 'requested_at' => now()];
    }
}
