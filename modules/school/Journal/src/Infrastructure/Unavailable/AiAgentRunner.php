<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Ai\AgentRunHandle;
use Journal\Application\Ports\Ai\AgentRunner;
use Journal\Application\Ports\Ai\AgentRunRequest;

/** A2.5: ai capability is not available in the school service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAgentRunner implements AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle
    {
        throw new CapabilityUnavailable('school.ai.agent_runner.run', 'ai', 'pending:school.ai.agent_runner.run');
    }
}
