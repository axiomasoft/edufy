<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm;

use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Infrastructure\Composition\FakeProviderGuard;
use AiCore\Infrastructure\Composition\OwnerAdmission;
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

        if ($driverName === 'fake') {
            FakeProviderGuard::assertAllowed('fake_llm');
        }

        return match ($driverName) {
            'openai' => app(Drivers\OpenAiLlmDriver::class)->complete($prompt, $options),
            'gemini' => app(Drivers\GeminiLlmDriver::class)->complete($prompt, $options),
            'anthropic' => app(Drivers\AnthropicLlmDriver::class)->complete($prompt, $options),
            'agenthub' => app(Drivers\AgentHubLlmDriver::class)->complete($prompt, $options),
            'fake' => OwnerAdmission::resolve($this->fake, FakeLlmDriver::class)->complete(prompt: $prompt, options: $options),
            '' => throw new LogicException('LLM driver is not configured.'),
            default => throw new LogicException("LLM driver [{$driverName}] is not registered."),
        };
    }
}
