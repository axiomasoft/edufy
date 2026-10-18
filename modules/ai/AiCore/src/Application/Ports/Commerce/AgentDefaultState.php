<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/AgentDefaultState (owner: commerce); owner protocol integration pending. */
final readonly class AgentDefaultState
{
    public function __construct(
        public string $id,
        public bool $enabled,
    ) {}
}
