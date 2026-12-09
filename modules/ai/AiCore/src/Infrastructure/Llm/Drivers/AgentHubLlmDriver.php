<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm\Drivers;

final class AgentHubLlmDriver extends OpenAiLlmDriver
{
    protected const string PROVIDER = 'agenthub';

    protected function parse(array $data, string $model): array
    {
        if (isset($data['receipt'])) {
            $assessment = (new \ControLLM\Contracts\Normalizers\AgentHubReceiptNormalizer)->assess(200,
                json_encode($data, JSON_THROW_ON_ERROR), new \ControLLM\Contracts\Data\ModelSpec('agenthub', $model), 'generate');
            if (! $assessment->usageVerified || $assessment->outcome !== \ControLLM\Contracts\Data\ReceiptOutcome::Success) {
                throw new \LogicException('Missing confirmed AgentHub charge.');
            }
            return [$data['result'], $assessment->usage];
        }
        return parent::parse($data, $model);
    }
}
