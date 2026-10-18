<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;

/** A2.4: ai capability is not available in the moderation service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAgentRunner implements AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle
    {
        throw new CapabilityUnavailable('moderation.ai.agent_runner.run', 'ai', 'pending:moderation.ai.agent_runner.run');
    }
}
