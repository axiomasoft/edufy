<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm\Drivers;

use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use ControLlm\Application\Metering\Normalizers\OpenAiUsageNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;

class OpenAiLlmDriver implements LlmPort
{
    protected const string PROVIDER = 'openai';

    public function complete(string $prompt, array $options = []): LlmResult
    {
        $config = config('aicore.providers.'.static::PROVIDER);
        if (DB::transactionLevel() !== 0 || empty($config['credential']) || empty($config['url']) || empty($config['model'])) {
            throw new LogicException('Provider connection unavailable.');
        }
        $model = $config['model'];
        $started = hrtime(true);
        [$headers, $body] = $this->request($config, $prompt, $options);
        if (isset($options['idempotency_key'])) {
            $headers['Idempotency-Key'] = $options['idempotency_key'];
        }
        $response = Http::acceptJson()->asJson()->withoutRedirecting()->connectTimeout(5)->timeout(90)
            ->withHeaders($headers)->post($config['url'], $body)->throw();
        $raw = $response->body();
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        [$text, $usage] = $this->parse($data, $model);
        if (! is_string($text) || $usage->hasUnknownCounters() || ! $usage->usageConfirmed) {
            throw new LogicException('Incomplete provider receipt.');
        }
        if (isset($options['on_receipt'])) {
            ($options['on_receipt'])($raw, $usage);
        }

        return new LlmResult($text, $model, $usage->uncachedInputTokens + $usage->cachedInputTokens + $usage->cacheWriteTokens,
            $usage->outputTokens + $usage->reasoningTokens, intdiv(hrtime(true) - $started, 1_000_000));
    }

    protected function request(array $config, string $prompt, array $options): array
    {
        return [['Authorization' => 'Bearer '.$config['credential']], ['model' => $config['model'],
            'messages' => [['role' => 'user', 'content' => $prompt]], 'max_completion_tokens' => $options['max_tokens'] ?? 4096]];
    }

    protected function parse(array $data, string $model): array
    {
        return [$data['choices'][0]['message']['content'] ?? null, (new OpenAiUsageNormalizer)->normalize($model, $data['usage'])];
    }
}
