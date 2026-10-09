<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AgentDefaultStateReader (owner: commerce); disposition pending:C4.1 (A2.4). */
interface AgentDefaultStateReader
{
    public function find(string $agentCode): ?AgentDefaultState;
}
