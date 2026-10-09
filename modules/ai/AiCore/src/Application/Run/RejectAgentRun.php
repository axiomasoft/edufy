<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\TaskConfirmation;

final readonly class RejectAgentRun
{
    public function __construct(private TaskConfirmation|false|null $confirmation = null) {}

    public function execute(string $taskId, string $actorId, string $reason): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->confirmation, \AiCore\Contracts\TaskConfirmation::class)->reject(taskId: $taskId, actorId: $actorId, reason: $reason);
    }
}
