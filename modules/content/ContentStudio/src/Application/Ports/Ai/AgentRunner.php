<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunner (owner: ai); disposition pending:C4.2 (A2.5). */
interface AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle;
}
