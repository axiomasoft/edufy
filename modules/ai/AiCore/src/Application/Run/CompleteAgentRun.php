<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;

final readonly class CompleteAgentRun
{
    public function __construct(private StateMachinePort|false|null $machines = null) {}

    public function execute(string $taskId, ?string $actorId = null): void
    {
        OwnerAdmission::require('ai.application.run.completeagentrun.execute');
        OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
            edge: 'task.complete',
            subjectType: 'ai_task',
            subjectId: $taskId,
            actorId: $actorId,
        );
    }
}
