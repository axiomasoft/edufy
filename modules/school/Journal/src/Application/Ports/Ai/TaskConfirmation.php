<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/TaskConfirmation (owner: ai); owning AI protocol pending. */
interface TaskConfirmation
{
    public function confirm(string $taskId, string $actorId, ?string $operationId = null): void;

    public function reject(string $taskId, string $actorId, string $reason): void;
}
