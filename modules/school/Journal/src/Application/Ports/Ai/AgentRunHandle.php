<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunHandle (owner: ai); owning AI protocol pending. */
final readonly class AgentRunHandle
{
    public function __construct(
        public string $taskId,
        public string $status,
        public bool $reused = false,
    ) {}
}
