<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Platform\Domain\Models\SetScopeLevel;

/** @extends Factory<SetScopeLevel> */
final class SetScopeLevelFactory extends Factory
{
    protected $model = SetScopeLevel::class;

    public function definition(): array
    {
        return ['key' => 'platform', 'precedence' => 99, 'carrier_table' => null, 'owner_module' => 'platform', 'resolvers' => ['set', 'kb'], 'description' => 'Платформенный хвост каскада', 'is_active' => true];
    }
}
