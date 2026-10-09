<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\StaffVerification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StaffVerification> */
final class StaffVerificationFactory extends Factory
{
    protected $model = StaffVerification::class;

    public function definition(): array
    {
        return ['school_id' => (string) Str::uuid(), 'status' => 'submitted', 'school_staff_id' => (string) Str::uuid()];
    }
}
