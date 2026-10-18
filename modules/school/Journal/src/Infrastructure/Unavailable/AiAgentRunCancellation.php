<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Ai\AgentRunCancellation;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiAgentRunCancellation implements AgentRunCancellation
{
    public function cancel(string $taskId, ?string $actorId = null): void
    {
        throw new CapabilityUnavailable('school.ai.agent_run_cancellation.cancel', 'ai', 'pending:school.ai.agent_run_cancellation.cancel');
    }
}
