<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Metering;

use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Contracts\LlmResult;
use AiCore\Contracts\MeteringPort;

final readonly class TaskFieldsMetering implements MeteringPort
{
    public function __construct(private AiTaskRunWriter|false|null $writer = null) {}

    public function record(string $taskId, LlmResult $result): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->writer, \AiCore\Application\Run\AiTaskRunWriter::class)->recordMetering(
            taskId: $taskId,
            model: $result->model,
            tokensIn: $result->tokensIn,
            tokensOut: $result->tokensOut,
            latencyMs: $result->latencyMs,
        );
    }
}
