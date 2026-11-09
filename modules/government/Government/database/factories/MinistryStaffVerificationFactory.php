<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaffVerification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<MinistryStaffVerification> */
final class MinistryStaffVerificationFactory extends Factory
{
    protected $model = MinistryStaffVerification::class;

    public function definition(): array
    {
        return ['user_id' => (string) Str::uuid7(), 'ministry_id' => Ministry::factory(),
            'submitted_by' => fn (array $a) => $a['user_id'], 'status' => 'submitted',
            'basis_kind' => 'order', 'basis_reference' => 'Order '.fake()->uuid(),
            'requested_until' => now()->addMonthsNoOverflow(6)->toDateString(), 'submitted_at' => now()];
    }

    /** Complete historical evidence for isolated setup; production uses MinistryVettingProcess. */
    public function approved(): static
    {
        return $this->state(fn () => ['status' => 'approved', 'prescreen_completed' => true,
            'basis_verified_offline' => true, 'basis_verified_at' => now(),
            'reviewed_by' => (string) Str::uuid7(), 'resolved_at' => now()]);
    }
}
