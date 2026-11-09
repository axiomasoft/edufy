<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\TaskConfirmation;
use AiCore\Infrastructure\Composition\OwnerAdmission;

final readonly class RejectAgentRun
{
    public function __construct(private TaskConfirmation|false|null $confirmation = null) {}

    public function execute(string $taskId, string $actorId, string $reason): void
    {
        OwnerAdmission::resolve($this->confirmation, TaskConfirmation::class)->reject(taskId: $taskId, actorId: $actorId, reason: $reason);
    }
}
