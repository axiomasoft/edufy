<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface AgentDefaultStateReader
{
    public function find(string $agentCode): ?AgentDefaultState;
}
