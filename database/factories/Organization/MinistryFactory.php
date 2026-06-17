<?php

declare(strict_types=1);

namespace Database\Factories\Organization;

use App\Models\Organization\Ministry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ministry>
 */
class MinistryFactory extends Factory
{
    protected $model = Ministry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Министерство образования '.fake()->city(),
            'region_id' => null,
            'code' => fake()->unique()->bothify('MIN-####'),
            'is_active' => true,
        ];
    }
}
