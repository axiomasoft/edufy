<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm\Drivers;

use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\ReceiptOutcome;
use ControLLM\Contracts\Normalizers\AgentHubReceiptNormalizer;

final class AgentHubLlmDriver extends OpenAiLlmDriver
{
    protected const string PROVIDER = 'agenthub';

    protected function parse(array $data, string $model): array
    {
        if (isset($data['receipt'])) {
            $assessment = (new AgentHubReceiptNormalizer)->assess(200,
                json_encode($data, JSON_THROW_ON_ERROR), new ModelSpec('agenthub', $model), 'generate');
            if (! $assessment->usageVerified || $assessment->outcome !== ReceiptOutcome::Success) {
                throw new \LogicException('Missing confirmed AgentHub charge.');
            }

            return [$data['result'], $assessment->usage];
        }

        return parent::parse($data, $model);
    }
}
