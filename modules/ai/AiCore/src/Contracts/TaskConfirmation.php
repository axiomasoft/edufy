<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface TaskConfirmation
{
    public function confirm(string $taskId, string $actorId): void;

    public function reject(string $taskId, string $actorId, string $reason): void;
}
