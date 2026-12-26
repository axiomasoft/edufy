<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm\Drivers;

use ControLLM\Contracts\Normalizers\GeminiNormalizer;

final class GeminiLlmDriver extends OpenAiLlmDriver
{
    protected const string PROVIDER = 'gemini';

    protected function request(array $config, string $prompt, array $options): array
    {
        return [['x-goog-api-key' => $config['credential']], ['contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => ['maxOutputTokens' => $options['provider_output_cap'] ?? $options['max_tokens'] ?? 4096,
                'thinkingConfig' => ['thinkingBudget' => $options['max_reasoning_tokens'] ?? 0]]]];
    }

    protected function parse(array $data, string $model): array
    {
        $parts = array_filter($data['candidates'][0]['content']['parts'], static fn ($part) => ! ($part['thought'] ?? false));

        return [implode('', array_column($parts, 'text')), (new GeminiNormalizer)->normalize($model, $data['usageMetadata'])];
    }
}
