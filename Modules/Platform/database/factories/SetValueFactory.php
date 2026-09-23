<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\SetDefinition;
use Platform\Domain\Models\SetValue;

/** @extends Factory<SetValue> */
final class SetValueFactory extends Factory
{
    protected $model = SetValue::class;

    public function definition(): array
    {
        return ['definition_key' => fn () => SetDefinition::factory()->create()->key, 'scope_level' => 'platform', 'scope_type' => null, 'scope_id' => null, 'value' => ['enabled' => false], 'updated_by' => null];
    }

    protected function store(Collection $results)
    {
        foreach ($results as $model) {
            app(SettingsPort::class)->put(key: $model->definition_key, level: $model->scope_level, scopeId: $model->scope_id, value: $model->value, updatedBy: $model->updated_by);
            $stored = SetValue::query()->where('definition_key', $model->definition_key)->where('scope_level', $model->scope_level)->where('scope_id', $model->scope_id)->firstOrFail();
            $model->setRawAttributes(attributes: $stored->getAttributes(), sync: true);
            $model->exists = true;
            $model->wasRecentlyCreated = true;
        }
    }
}
