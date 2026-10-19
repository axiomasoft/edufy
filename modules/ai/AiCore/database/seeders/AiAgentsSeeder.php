<?php

declare(strict_types=1);

namespace AiCore\Database\Seeders;

use AiCore\Contracts\AgentRegistry;
use AiCore\Domain\Models\AiAgent;
use Illuminate\Database\Seeder;

final class AiAgentsSeeder extends Seeder
{
    public function run(): void
    {
        $registry = app(AgentRegistry::class);

        foreach ($registry->all() as $definition) {
            AiAgent::query()->updateOrCreate(
                attributes: ['code' => $definition->code],
                values: [
                    'name' => $definition->name,
                    'description' => $definition->description,
                    'autonomy' => $definition->autonomyFloor->value,
                    'default_enabled' => $definition->defaultEnabled,
                    'credit_price' => 0,
                    'config' => [
                        'confirm_required' => $definition->confirmRequired,
                        'side_effect' => $definition->sideEffect->value,
                        'contour' => $definition->contour->value,
                        'capability_slug' => $definition->capabilitySlug,
                        'entitlement_slug' => $definition->entitlementSlug,
                        'subject_types' => $definition->subjectTypes,
                        'hard_floor' => $definition->hardFloor,
                    ],
                    'is_active' => true,
                ],
            );
        }
    }
}
