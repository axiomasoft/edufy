<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Metering;

use AiCore\Application\Run\AiTaskRunWriter;
use AiCore\Contracts\LlmResult;
use AiCore\Contracts\MeteringPort;

final readonly class TaskFieldsMetering implements MeteringPort
{
    public function __construct(private AiTaskRunWriter $writer) {}

    public function record(string $taskId, LlmResult $result): void
    {
        $this->writer->recordMetering(
            taskId: $taskId,
            model: $result->model,
            tokensIn: $result->tokensIn,
            tokensOut: $result->tokensOut,
            latencyMs: $result->latencyMs,
        );
    }
}
