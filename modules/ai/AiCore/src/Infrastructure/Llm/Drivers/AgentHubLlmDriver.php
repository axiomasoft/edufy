<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Llm\Drivers;

use ControLlm\Application\Metering\Normalizers\OpenAiUsageNormalizer;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Support\Str;

final class AgentHubLlmDriver extends OpenAiLlmDriver
{
    protected const string PROVIDER = 'agenthub';

    protected function parse(array $data, string $model): array
    {
        if (isset($data['receipt'])) {
            $id = (string) Str::uuid7();
            $receipt = (new OpenAiUsageNormalizer)->normalizeReceipt(
                json_encode($data, JSON_THROW_ON_ERROR),
                new ModelSpec('openai', $model),
                new AttemptBinding($id, $id),
            );
            if (! $receipt->usageVerified || $receipt->outcome !== ReceiptOutcome::Success || $receipt->usage === null) {
                throw new \LogicException('Missing confirmed AgentHub charge.');
            }

            return [$data['result'], $receipt->usage];
        }

        return parent::parse($data, $model);
    }
}
