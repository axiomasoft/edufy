<?php

declare(strict_types=1);

namespace AiCore\Contracts;

use AiCore\Contracts\Enums\AgentAutonomy;

interface AgentRegistry
{
    public function register(AgentDefinition $definition): void;

    public function get(string $code): AgentDefinition;

    /**
     * @return list<AgentDefinition>
     */
    public function all(): array;

    public function effectiveAutonomy(string $code, string $schoolId): AgentAutonomy;
}
