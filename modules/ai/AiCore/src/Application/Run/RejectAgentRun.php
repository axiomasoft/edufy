<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Contracts\TaskConfirmation;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class RejectAgentRun
{
    public function __construct(private TaskConfirmation|false|null $confirmation = null) {}

    public function execute(string $taskId, string $actorId, string $reason): void
    {
        RuntimeOwnerAdmission::resolveCollaborator($this->confirmation, TaskConfirmation::class)->reject(taskId: $taskId, actorId: $actorId, reason: $reason);
    }
}
