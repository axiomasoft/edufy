<?php

declare(strict_types=1);

namespace Database\Factories\Tutoring;

use App\Enums\Tutoring\RegistrationStatus;
use App\Models\Tutoring\TutoringRegistration;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TutoringRegistration>
 */
class TutoringRegistrationFactory extends Factory
{
    protected $model = TutoringRegistration::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'registrant_id' => User::factory(),
            'region_id' => null,
            'status' => RegistrationStatus::Active,
            'subscription_id' => null,
        ];
    }
}
