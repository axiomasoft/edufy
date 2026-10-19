<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunHandle (owner: ai); requires the owning protocol configuration. */
final readonly class AgentRunHandle
{
    public function __construct(
        public string $taskId,
        public string $status,
        public bool $reused = false,
    ) {}
}
