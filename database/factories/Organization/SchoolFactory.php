<?php

declare(strict_types=1);

namespace Database\Factories\Organization;

use App\Enums\Organization\SchoolPlan;
use App\Enums\Organization\SchoolType;
use App\Models\Organization\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<School>
 */
class SchoolFactory extends Factory
{
    protected $model = School::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ministry_id' => null,
            'region_id' => null,
            'program_id' => null,
            'name' => 'Школа № '.fake()->numberBetween(1, 2000),
            'type' => fake()->randomElement(SchoolType::cases()),
            'city' => fake()->city(),
            'address' => fake()->address(),
            'inn' => fake()->unique()->numerify('############'),
            'contact_email' => fake()->companyEmail(),
            'contact_phone' => fake()->phoneNumber(),
            'plan' => fake()->randomElement(SchoolPlan::cases()),
            'is_active' => true,
            'onboarded_at' => null,
        ];
    }
}
