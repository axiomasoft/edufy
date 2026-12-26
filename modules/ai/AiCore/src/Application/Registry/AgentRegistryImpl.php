<?php

declare(strict_types=1);

namespace AiCore\Application\Registry;

use AiCore\Contracts\AgentDefinition;
use AiCore\Contracts\AgentRegistry;
use AiCore\Contracts\Enums\AgentAutonomy;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;

final class AgentRegistryImpl implements AgentRegistry
{
    /** @var array<string, AgentDefinition> */
    private array $definitions = [];

    public function __construct(private readonly ResolveEffectiveAutonomy|false|null $autonomy = null) {}

    public function register(AgentDefinition $definition): void
    {
        if ($definition->code === '') {
            throw new LogicException('Код агента не может быть пустым.');
        }

        if (isset($this->definitions[$definition->code])) {
            throw new LogicException("Агент {$definition->code} уже зарегистрирован.");
        }

        $capabilities = config(key: 'aicore.api_capabilities', default: []);
        if (! is_array($capabilities) || ! in_array($definition->capabilitySlug, $capabilities, true)) {
            throw new LogicException("Capability {$definition->capabilitySlug} не зарегистрирован в каталоге api.");
        }

        $this->definitions[$definition->code] = $definition;
    }

    public function get(string $code): AgentDefinition
    {
        return $this->definitions[$code] ?? throw new LogicException("Незарегистрированный агент {$code}.");
    }

    /**
     * @return list<AgentDefinition>
     */
    public function all(): array
    {
        return array_values($this->definitions);
    }

    public function effectiveAutonomy(string $code, string $schoolId): AgentAutonomy
    {
        return RuntimeOwnerAdmission::resolveCollaborator($this->autonomy, ResolveEffectiveAutonomy::class)->resolve(definition: $this->get(code: $code), schoolId: $schoolId);
    }
}
