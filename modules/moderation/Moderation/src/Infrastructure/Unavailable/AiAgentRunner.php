<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Ai\AgentRunHandle;
use Moderation\Application\Ports\Ai\AgentRunner;
use Moderation\Application\Ports\Ai\AgentRunRequest;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiAgentRunner implements AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle
    {
        throw new CapabilityUnavailable('moderation.ai.agent_runner.run', 'ai', 'pending:moderation.ai.agent_runner.run');
    }
}
