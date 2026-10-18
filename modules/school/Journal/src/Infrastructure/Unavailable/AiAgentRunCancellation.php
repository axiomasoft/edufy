<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Ai\AgentRunCancellation;

/** A2.5: ai capability is not available in the school service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAgentRunCancellation implements AgentRunCancellation
{
    public function cancel(string $taskId, ?string $actorId = null): void
    {
        throw new CapabilityUnavailable('school.ai.agent_run_cancellation.cancel', 'ai', 'pending:school.ai.agent_run_cancellation.cancel');
    }
}
