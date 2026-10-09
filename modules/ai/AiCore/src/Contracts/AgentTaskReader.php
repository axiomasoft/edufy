<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface AgentTaskReader
{
    public function status(string $taskId): string;

    /** @return array<string, mixed>|null */
    public function output(string $taskId): ?array;

    public function isAwaitingConfirmation(string $taskId): bool;

    public function isAttested(string $taskId): bool;

    public function isCancellable(string $taskId): bool;
}
