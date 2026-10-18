<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunner (owner: ai); owner integration pending. */
interface AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle;
}
