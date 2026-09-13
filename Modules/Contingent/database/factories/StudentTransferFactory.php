<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\StudentTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StudentTransfer> */
final class StudentTransferFactory extends Factory
{
    protected $model = StudentTransfer::class;

    public function definition(): array
    {
        return ['student_id' => fake()->uuid(), 'status' => 'draft', 'initiated_by' => fake()->uuid(), 'requested_at' => now()];
    }
}
