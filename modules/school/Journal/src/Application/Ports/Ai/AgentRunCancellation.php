<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunCancellation (owner: ai); owning AI protocol pending. */
interface AgentRunCancellation
{
    public function cancel(string $taskId, ?string $actorId = null): void;
}
