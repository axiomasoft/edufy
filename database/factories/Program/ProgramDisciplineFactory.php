<?php

declare(strict_types=1);

namespace Database\Factories\Program;

use App\Models\Education\Discipline;
use App\Models\Program\Program;
use App\Models\Program\ProgramDiscipline;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProgramDiscipline>
 */
class ProgramDisciplineFactory extends Factory
{
    protected $model = ProgramDiscipline::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'program_id' => Program::factory(),
            'discipline_id' => Discipline::factory(),
            'hours_per_week' => fake()->numberBetween(1, 6),
            'is_mandatory' => true,
        ];
    }
}
