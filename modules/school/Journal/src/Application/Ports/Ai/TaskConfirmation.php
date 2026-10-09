<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/TaskConfirmation (owner: ai); disposition pending:C4.2 (A2.5). */
interface TaskConfirmation
{
    public function confirm(string $taskId, string $actorId): void;

    public function reject(string $taskId, string $actorId, string $reason): void;
}
