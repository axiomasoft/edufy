<?php

declare(strict_types=1);

namespace Database\Factories\Organization;

use App\Models\Organization\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Region>
 */
class RegionFactory extends Factory
{
    protected $model = Region::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->regexify('[A-Z]{2}-[A-Z]{3}'),
            'name' => fake()->city(),
            'country' => 'RU',
            'ministry_id' => null,
            'is_active' => true,
        ];
    }
}
