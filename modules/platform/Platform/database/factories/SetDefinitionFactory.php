<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Platform\Domain\Models\SetDefinition;

/** @extends Factory<SetDefinition> */
final class SetDefinitionFactory extends Factory
{
    protected $model = SetDefinition::class;

    public function definition(): array
    {
        return ['key' => 'fixture.'.fake()->unique()->lexify('????????'), 'category' => 'platform', 'value_type' => 'json', 'default_value' => ['enabled' => true], 'constraints' => null, 'scope_levels' => [], 'description' => 'Изолированная настройка', 'is_active' => true];
    }
}
