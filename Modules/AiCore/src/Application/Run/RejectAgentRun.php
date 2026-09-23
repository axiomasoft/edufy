<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\TaskConfirmation;

final readonly class RejectAgentRun
{
    public function __construct(private TaskConfirmation $confirmation) {}

    public function execute(string $taskId, string $actorId, string $reason): void
    {
        $this->confirmation->reject(taskId: $taskId, actorId: $actorId, reason: $reason);
    }
}
