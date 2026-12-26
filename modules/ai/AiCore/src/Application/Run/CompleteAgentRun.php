<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class CompleteAgentRun
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    public function execute(string $taskId, ?string $actorId = null): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.run.completeagentrun.execute', 'ai');
        RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'task.complete',
            subjectType: 'ai_task',
            subjectId: $taskId,
            actorId: $actorId,
        );
    }
}
