<?php

declare(strict_types=1);

namespace Database\Factories\Organization;

use App\Models\Organization\School;
use App\Models\Organization\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolClass>
 */
class SchoolClassFactory extends Factory
{
    protected $model = SchoolClass::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'name' => fake()->numberBetween(1, 11).fake()->randomElement(['А', 'Б', 'В']),
            'grade' => fake()->numberBetween(1, 11),
            'year' => 2026,
            'is_active' => true,
        ];
    }
}
