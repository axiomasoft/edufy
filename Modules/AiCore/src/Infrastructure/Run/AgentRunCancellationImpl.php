<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Run;

use AiCore\Application\Run\CancelAgentRun;
use AiCore\Contracts\AgentRunCancellation;

final readonly class AgentRunCancellationImpl implements AgentRunCancellation
{
    public function __construct(private CancelAgentRun $cancel) {}

    public function cancel(string $taskId, ?string $actorId = null): void
    {
        $this->cancel->execute(taskId: $taskId, actorId: $actorId);
    }
}
