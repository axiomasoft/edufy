<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Routing\DeploymentInvocationUsageReceipt;
use AiCore\Contracts\Routing\DeploymentRouteDecision;
use AiCore\Contracts\Routing\MultiDeploymentRoutingPort;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableMultiDeploymentRouting implements MultiDeploymentRoutingPort
{
    public function routeInvocation(
        string $schoolId,
        string $sessionId,
        string $invocationId,
        string $taskType,
        string $residencyPolicy,
        string $cacheKey,
        array $candidateDeployments,
        bool $allowFallback = true,
    ): DeploymentRouteDecision {
        throw new CapabilityUnavailable('ai.routing.multi_deployment', 'ai', 'multiple_provider_credentials_and_data_policies_not_configured');
    }

    public function recordFallbackAndUsage(
        string $schoolId,
        string $sessionId,
        string $invocationId,
        string $primaryDeploymentId,
        ?string $selectedDeploymentId,
        string $fallbackReason,
        int $promptTokens,
        int $cachedPromptTokens,
        int $completionTokens,
        int $costMinorUnits,
        string $certainty = 'actual',
    ): DeploymentInvocationUsageReceipt {
        throw new CapabilityUnavailable('ai.routing.multi_deployment', 'ai', 'multiple_provider_credentials_and_data_policies_not_configured');
    }
}
