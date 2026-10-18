<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Ai\AgentRunHandle;
use ContentStudio\Application\Ports\Ai\AgentRunner;
use ContentStudio\Application\Ports\Ai\AgentRunRequest;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: ai capability is not available in the content service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAgentRunner implements AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle
    {
        throw new CapabilityUnavailable('content.ai.agent_runner.run', 'ai', 'pending:content.ai.agent_runner.run');
    }
}
