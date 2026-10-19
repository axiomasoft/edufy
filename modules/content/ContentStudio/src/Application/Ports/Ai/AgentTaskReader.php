<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AgentTaskReader (owner: ai); requires the owning protocol configuration. */
interface AgentTaskReader
{
    public function status(string $taskId): string;

    /** @return array<string, mixed>|null */
    public function output(string $taskId): ?array;

    public function isAwaitingConfirmation(string $taskId): bool;

    public function isAttested(string $taskId): bool;

    public function isCancellable(string $taskId): bool;
}
