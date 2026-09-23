<?php

declare(strict_types=1);

namespace Clubs\Database\Factories;

use Clubs\Domain\Models\ClubStaffVerification;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClubStaffVerification> */
final class ClubStaffVerificationFactory extends Factory
{
    protected $model = ClubStaffVerification::class;

    public function definition(): array
    {
        return ['status' => 'submitted', 'school_id' => null];
    }
}
