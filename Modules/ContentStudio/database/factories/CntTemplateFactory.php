<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Models\CntTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CntTemplate> */
final class CntTemplateFactory extends Factory
{
    protected $model = CntTemplate::class;

    public function definition(): array
    {
        return [
            'template_key' => 'tpl.'.fake()->unique()->lexify('????????'),
            'title' => fake()->sentence(3),
            'structure' => ['beats' => ['hook', 'main', 'frame']],
            'is_active' => true,
        ];
    }
}
