<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AgentDefaultState (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
final readonly class AgentDefaultState
{
    public function __construct(
        public string $id,
        public bool $enabled,
    ) {}
}
