<?php

declare(strict_types=1);

namespace AiCore\Application\Registry;

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\Enums\AgentAutonomy;
use Platform\Contracts\SettingsPort;

final readonly class ResolveEffectiveAutonomy
{
    public function __construct(private SettingsPort $settings) {}

    public function resolve(AgentDefinition $definition, string $schoolId): AgentAutonomy
    {
        $value = $this->settings->resolve(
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
