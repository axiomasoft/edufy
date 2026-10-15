<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AgentDefaultStateReader (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
interface AgentDefaultStateReader
{
    public function find(string $agentCode): ?AgentDefaultState;
}
