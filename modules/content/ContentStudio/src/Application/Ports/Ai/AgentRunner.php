<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunner (owner: ai); requires the owning protocol configuration. */
interface AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle;
}
