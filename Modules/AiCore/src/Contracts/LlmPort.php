<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface LlmPort
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function complete(string $prompt, array $options = []): LlmResult;
}
