<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<School> */
final class SchoolFactory extends Factory
{
    protected $model = School::class;

    public function definition(): array
    {
        return ['name' => fake()->company().' School', 'type_id' => null, 'network_id' => null, 'city' => fake()->city(), 'address' => fake()->address(), 'inn' => fake()->unique()->numerify('############'), 'contact_email' => fake()->companyEmail(), 'contact_phone' => fake()->phoneNumber(), 'timezone' => 'Europe/Moscow', 'settings' => null, 'public_slug' => fake()->unique()->slug(), 'plan' => 'pilot', 'is_active' => true, 'onboarded_at' => null];
    }
}
