<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunCancellation (owner: ai); disposition pending:C4.2 (A2.5). */
interface AgentRunCancellation
{
    public function cancel(string $taskId, ?string $actorId = null): void;
}
