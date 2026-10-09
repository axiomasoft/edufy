<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Government\Domain\Models\MinistryStaffVerification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<MinistryStaff> */
final class MinistryStaffFactory extends Factory
{
    protected $model = MinistryStaff::class;

    public function definition(): array
    {
        return [
            'user_id' => (string) Str::uuid7(),
            'ministry_id' => Ministry::factory(),
            'position' => fake()->jobTitle(),
            'expires_at' => now()->addMonthsNoOverflow(6)->toDateString(),
            'verification_id' => fn (array $a) => MinistryStaffVerification::factory()->approved()->create([
                'user_id' => $a['user_id'], 'ministry_id' => $a['ministry_id'],
                'requested_until' => $a['expires_at'],
            ])->id,
            'appointed_at' => now('UTC')->toDateString(),
            'revoked_at' => null,
            'is_active' => true,
        ];
    }
}
