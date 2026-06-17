<?php

declare(strict_types=1);

namespace Database\Factories\Program;

use App\Enums\Program\ProgramOverrideMode;
use App\Models\Organization\Region;
use App\Models\Program\Program;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Program>
 */
class ProgramFactory extends Factory
{
    protected $model = Program::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'region_id' => Region::factory(),
            'name' => 'Программа '.fake()->year().'–'.((int) fake()->year() + 1).' учебного года',
            'academic_year' => 2026,
            'grade_from' => 1,
            'grade_to' => 11,
            'default_methodology_id' => null,
            'ministry_approved' => false,
            'approved_at' => null,
            'parent_program_id' => null,
            'inherit_disciplines' => true,
            'inherit_materials' => true,
            'inherit_methodology' => true,
            'override_mode' => ProgramOverrideMode::Extend,
            'is_active' => true,
        ];
    }
}
