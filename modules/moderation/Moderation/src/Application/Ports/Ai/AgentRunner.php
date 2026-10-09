<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentRunner (owner: ai); disposition pending:C4.2 (A2.4). */
interface AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle;
}
