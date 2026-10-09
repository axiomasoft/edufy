<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class AgentRunHandle
{
    public function __construct(
        public string $taskId,
        public string $status,
        public bool $reused = false,
    ) {}
}
