<?php

declare(strict_types=1);

namespace AiCore\Application\Registry;

use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\Enums\AgentAutonomy;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Validation\ValidationException;

final readonly class ResolveEffectiveAutonomy
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    public function resolve(AgentDefinition $definition, string $schoolId): AgentAutonomy
    {
        RuntimeOwnerAdmission::requireFor('ai.application.registry.resolveeffectiveautonomy.resolve', 'ai');
        $value = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
            key: $this->autonomyKey(code: $definition->code),
            scopeIds: ['school' => $schoolId],
        );

        if (! is_string($value)) {
            return $definition->autonomyFloor;
        }

        $autonomy = AgentAutonomy::from($value);
        $order = [AgentAutonomy::Auto->value => 0, AgentAutonomy::Confirm->value => 1, AgentAutonomy::Assist->value => 2];
        if ($definition->hardFloor && $order[$autonomy->value] < $order[$definition->autonomyFloor->value]) {
            throw ValidationException::withMessages(['autonomy' => ['Автономность ниже обязательного минимума агента.']]);
        }

        return $autonomy;
    }

    public function autonomyKey(string $code): string
    {
        return 'ai.agent_autonomy.'.$code;
    }
}
