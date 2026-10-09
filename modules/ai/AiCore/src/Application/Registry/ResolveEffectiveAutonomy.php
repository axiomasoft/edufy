<?php

declare(strict_types=1);

namespace AiCore\Application\Registry;

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\Enums\AgentAutonomy;
use AiCore\Application\Ports\Platform\SettingsPort;

final readonly class ResolveEffectiveAutonomy
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function resolve(AgentDefinition $definition, string $schoolId): AgentAutonomy
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.registry.resolveeffectiveautonomy.resolve');
        $value = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(
            key: $this->autonomyKey(code: $definition->code),
            scopeIds: ['school' => $schoolId],
        );

        if (! is_string($value)) {
            return $definition->autonomyFloor;
        }

        return AgentAutonomy::from($value);
    }

    public function autonomyKey(string $code): string
    {
        return 'ai.agent_autonomy.'.$code;
    }
}
