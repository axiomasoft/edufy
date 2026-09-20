<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface MeteringPort
{
    public function record(string $taskId, LlmResult $result): void;
}
