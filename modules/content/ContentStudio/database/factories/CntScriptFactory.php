<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CntScript> */
final class CntScriptFactory extends Factory
{
    protected $model = CntScript::class;

    public function definition(): array
    {
        return [
            'module_id' => CntModule::factory(),
            'template_id' => CntTemplate::factory(),
            'version' => 1,
            'visual_stream' => fake()->paragraph(),
            'audio_stream' => fake()->paragraph(),
            'status' => 'draft',
        ];
    }
}
