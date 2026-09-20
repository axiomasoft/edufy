<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use Platform\Contracts\StateMachinePort;

final readonly class CompleteAgentRun
{
    public function __construct(private StateMachinePort $machines) {}

    public function execute(string $taskId, ?string $actorId = null): void
    {
        $this->machines->fire(
            edge: 'task.complete',
            subjectType: 'ai_task',
            subjectId: $taskId,
            actorId: $actorId,
        );
    }
}
