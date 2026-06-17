<?php

declare(strict_types=1);

namespace Database\Factories\Program;

use App\Models\Education\Material;
use App\Models\Program\ProgramDiscipline;
use App\Models\Program\ProgramMaterial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProgramMaterial>
 */
class ProgramMaterialFactory extends Factory
{
    protected $model = ProgramMaterial::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'program_discipline_id' => ProgramDiscipline::factory(),
            'material_id' => Material::factory(),
            'is_primary' => true,
            'override_scope' => null,
        ];
    }
}
