<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AgentDefaultStateReader (owner: commerce); owner protocol integration pending. */
interface AgentDefaultStateReader
{
    public function find(string $agentCode): ?AgentDefaultState;
}
