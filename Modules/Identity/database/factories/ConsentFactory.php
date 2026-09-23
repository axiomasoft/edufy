<?php

declare(strict_types=1);

namespace Identity\Database\Factories;

use Identity\Domain\Models\Consent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Consent> */
final class ConsentFactory extends Factory
{
    protected $model = Consent::class;

    public function definition(): array
    {
        return [
            'parent_id' => fake()->uuid(),
            'student_id' => fake()->uuid(),
            'school_id' => fake()->uuid(),
            'type' => 'personal_data',
            'policy_version' => '1.0',
            'granted' => true,
            'granted_at' => now(),
        ];
    }
}
