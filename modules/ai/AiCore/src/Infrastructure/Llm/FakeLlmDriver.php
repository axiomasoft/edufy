<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm;

use AiCore\Contracts\LlmPort;
use AiCore\Contracts\LlmResult;
use AiCore\Infrastructure\Composition\FakeProviderGuard;

final readonly class FakeLlmDriver implements LlmPort
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function complete(string $prompt, array $options = []): LlmResult
    {
        FakeProviderGuard::assertAllowed('fake_llm');
        $model = is_string($options['model'] ?? null) ? $options['model'] : 'fake-llm';
        $agentCode = $options['agent_code'] ?? null;
        $promptHash = substr(hash('sha256', $prompt), 0, 16);
        $text = match ($agentCode) {
            'homework_check' => json_encode(value: [
                'preview' => [
                    'ai_feedback' => [['task' => 1, 'comment' => 'Верное решение.']],
                    'ai_suggested_value' => '5',
                    'ai_confidence' => 0.9,
                ],
            ], flags: JSON_THROW_ON_ERROR),
            'crisis' => json_encode(value: [
                'detected' => true,
                'category' => 'self_harm',
                'confidence' => 0.95,
                'excerpt' => 'synthetic crisis signal',
            ], flags: JSON_THROW_ON_ERROR),
            'moderation' => json_encode(value: [
                'verdict' => 'allow',
                'labels' => [],
            ], flags: JSON_THROW_ON_ERROR),
            'content_script_writer' => json_encode(value: [
                'visual_stream' => 'visual-from-ai:'.$promptHash,
                'audio_stream' => 'audio-from-ai:'.$promptHash,
                'scenes' => [
                    [
                        'sequence' => 1,
                        'description' => 'scene-from-ai:'.$promptHash,
                        'duration_seconds' => 42,
                    ],
                ],
            ], flags: JSON_THROW_ON_ERROR),
            'content_consistency_check' => $this->encodeConsistencyOutput(prompt: $prompt),
            'content_assembly' => $this->encodeAssemblyOutput(prompt: $prompt),
            'report_dictation' => json_encode(value: [
                'route_to' => 'tch_reports',
                'structured_draft' => [
                    'kind' => 'lesson_report',
                    'text' => 'Черновик отчёта',
                ],
            ], flags: JSON_THROW_ON_ERROR),
            default => json_encode(value: ['preview' => 'stub', 'prompt_hash' => $promptHash], flags: JSON_THROW_ON_ERROR),
        };

        return new LlmResult(
            text: $text,
            model: $model,
            tokensIn: (int) ceil(strlen($prompt) / 4),
            tokensOut: (int) ceil(strlen($text) / 4),
            latencyMs: 1,
        );
    }

    private function encodeConsistencyOutput(string $prompt): string
    {
        $payload = json_decode($prompt, true);
        $forceFail = is_array($payload) && ($payload['force_fail'] ?? false) === true;

        return json_encode(value: [
            'passed' => ! $forceFail,
            'verdict' => $forceFail ? 'mismatch' : 'consistent',
        ], flags: JSON_THROW_ON_ERROR);
    }

    private function encodeAssemblyOutput(string $prompt): string
    {
        $payload = json_decode($prompt, true);
        $moduleId = is_array($payload) && is_string($payload['module_id'] ?? null)
            ? $payload['module_id']
            : 'unknown-module';

        return json_encode(value: [
            'storage_ref' => 'assembled/'.$moduleId,
            'asset_type' => 'final_render',
        ], flags: JSON_THROW_ON_ERROR);
    }
}
