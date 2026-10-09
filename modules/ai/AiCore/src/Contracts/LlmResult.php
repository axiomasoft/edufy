<?php

declare(strict_types=1);

namespace AiCore\Contracts;

final readonly class LlmResult
{
    public function __construct(
        public string $text,
        public string $model,
        public int $tokensIn,
        public int $tokensOut,
        public int $latencyMs,
    ) {}
}
