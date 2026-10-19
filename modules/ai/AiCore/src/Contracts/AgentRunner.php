<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface AgentRunner
{
    public function run(AgentRunRequest $request): AgentRunHandle;
}
