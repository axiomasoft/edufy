<?php

declare(strict_types=1);

namespace AiCore\Contracts\Routing;

final readonly class DeploymentInvocationUsageReceipt
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $sessionId,
        public string $invocationId,
        public string $primaryDeploymentId,
        public ?string $selectedDeploymentId,
        public bool $fallbackOccurred,
        public string $fallbackReason,
        public int $promptTokens,
        public int $cachedPromptTokens,
        public int $completionTokens,
        public int $costMinorUnits,
        public string $certainty,
        public string $settlementAction,
        public array $metadata = [],
    ) {}
}
