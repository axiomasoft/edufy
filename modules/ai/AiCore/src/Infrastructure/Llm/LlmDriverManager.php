<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm;

use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use LogicException;

final readonly class LlmDriverManager implements LlmPort
{
    public function __construct(private FakeLlmDriver|false|null $fake = null) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function complete(string $prompt, array $options = []): LlmResult
    {
        $driver = config(key: 'aicore.llm.driver');
        $driverName = is_string($driver) ? $driver : '';

        return match ($driverName) {
            'fake' => \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->fake, \AiCore\Infrastructure\Llm\FakeLlmDriver::class)->complete(prompt: $prompt, options: $options),
            '' => throw new LogicException('LLM driver is not configured.'),
            default => throw new LogicException("LLM driver [{$driverName}] is not registered."),
        };
    }
}
