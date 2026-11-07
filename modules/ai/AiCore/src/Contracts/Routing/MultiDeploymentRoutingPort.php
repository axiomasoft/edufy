<?php

declare(strict_types=1);

namespace AiCore\Contracts\Routing;

interface MultiDeploymentRoutingPort
{
    /**
     * @param  list<array{deployment_id: string, provider: string, region: string, healthy: bool, residency_approved: bool, cache_namespace?: string}>  $candidateDeployments
     */
    public function routeInvocation(
        string $schoolId,
        string $sessionId,
        string $invocationId,
        string $taskType,
        string $residencyPolicy,
        string $cacheKey,
        array $candidateDeployments,
        bool $allowFallback = true,
    ): DeploymentRouteDecision;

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
    ): DeploymentInvocationUsageReceipt;
}
