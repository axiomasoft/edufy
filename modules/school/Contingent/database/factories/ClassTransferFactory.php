<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\ClassTransfer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ClassTransfer> */
final class ClassTransferFactory extends Factory
{
    protected $model = ClassTransfer::class;

    public function definition(): array
    {
        return ['school_id' => (string) Str::uuid(), 'status' => 'requested', 'student_id' => (string) Str::uuid(), 'from_class_id' => (string) Str::uuid(), 'to_class_id' => (string) Str::uuid(), 'initiated_by' => (string) Str::uuid(), 'requested_at' => now()];
    }
}
