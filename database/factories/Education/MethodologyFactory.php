<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Enums\Education\MethodologyScope;
use App\Models\Education\Methodology;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Methodology>
 */
class MethodologyFactory extends Factory
{
    protected $model = Methodology::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->slug(2),
            'name' => fake()->words(3, true),
            'description' => fake()->sentence(),
            'author' => fake()->name(),
            'scope' => fake()->randomElement(MethodologyScope::cases()),
            'ministry_id' => null,
            'school_id' => null,
            'is_active' => true,
        ];
    }
}
