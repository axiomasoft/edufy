<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunner (owner: ai); owning AI protocol pending. */
interface AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle;
}
