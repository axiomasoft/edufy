<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AgentDefaultState (owner: commerce); disposition pending:C4.1 (A2.4). */
final readonly class AgentDefaultState
{
    public function __construct(
        public string $id,
        public bool $enabled,
    ) {}
}
