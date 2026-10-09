<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface AgentRunCancellation
{
    public function cancel(string $taskId, ?string $actorId = null): void;
}
