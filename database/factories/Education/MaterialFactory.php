<?php

declare(strict_types=1);

namespace Database\Factories\Education;

use App\Enums\Education\MaterialScope;
use App\Enums\Education\MaterialType;
use App\Models\Education\Discipline;
use App\Models\Education\Material;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Material>
 */
class MaterialFactory extends Factory
{
    protected $model = Material::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'discipline_id' => Discipline::factory(),
            'type' => fake()->randomElement(MaterialType::cases()),
            'title' => fake()->sentence(3),
            'author' => fake()->name(),
            'publisher' => fake()->company(),
            'edition_year' => fake()->numberBetween(2015, 2026),
            'grade' => fake()->numberBetween(1, 11),
            'scope' => fake()->randomElement(MaterialScope::cases()),
            'ministry_id' => null,
            'region_id' => null,
            'school_id' => null,
            'is_digitized' => false,
            'digital_textbook_id' => null,
            'is_active' => true,
        ];
    }
}
