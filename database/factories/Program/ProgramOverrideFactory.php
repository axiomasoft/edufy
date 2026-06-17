<?php

declare(strict_types=1);

namespace Database\Factories\Program;

use App\Enums\Program\OverrideAction;
use App\Enums\Program\OverrideEntityType;
use App\Models\Program\Program;
use App\Models\Program\ProgramOverride;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProgramOverride>
 */
class ProgramOverrideFactory extends Factory
{
    protected $model = ProgramOverride::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'program_id' => Program::factory(),
            'entity_type' => fake()->randomElement(OverrideEntityType::cases()),
            'entity_id' => fake()->uuid(),
            'override_action' => fake()->randomElement(OverrideAction::cases()),
            'replacement_entity_id' => null,
            'comment' => fake()->sentence(),
        ];
    }
}
