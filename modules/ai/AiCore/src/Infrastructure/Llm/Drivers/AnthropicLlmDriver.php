<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm\Drivers;

use ControLLM\Contracts\Normalizers\AnthropicNormalizer;

final class AnthropicLlmDriver extends OpenAiLlmDriver
{
    protected const string PROVIDER = 'anthropic';

    protected function request(array $config, string $prompt, array $options): array
    {
        return [['x-api-key' => $config['credential'], 'anthropic-version' => '2023-06-01'], ['model' => $config['model'],
            'messages' => [['role' => 'user', 'content' => $prompt]], 'max_tokens' => $options['max_tokens'] ?? 4096]];
    }

    protected function parse(array $data, string $model): array
    {
        $text = array_column(array_filter($data['content'], static fn ($part) => $part['type'] === 'text'), 'text');

        return [implode('', $text), (new AnthropicNormalizer)->normalize($model, $data['usage'])];
    }
}
