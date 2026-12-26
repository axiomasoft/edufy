<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use AiCore\Contracts\Routing\DeploymentInvocationUsageReceipt;
use AiCore\Contracts\Routing\DeploymentRouteDecision;
use AiCore\Contracts\Routing\MultiDeploymentRoutingPort;
use LogicException;

final class ControLlmMultiDeploymentRouter implements MultiDeploymentRoutingPort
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
    ): DeploymentRouteDecision {
        $failed = null;
        $rejected = [];
        foreach ($candidateDeployments as $deployment) {
            if (! $allowFallback && $rejected !== []) {
                break;
            }
            if (! $deployment['residency_approved'] || ($residencyPolicy === 'ru_local_only' && $deployment['region'] !== 'ru-central1')) {
                $rejected[] = $deployment['deployment_id'].':residency_denied';

                continue;
            }
            if (! $deployment['healthy']) {
                $failed ??= $deployment['deployment_id'];
                $rejected[] = $deployment['deployment_id'].':unhealthy';

                continue;
            }

            return new DeploymentRouteDecision($schoolId, $sessionId, $invocationId, $deployment['deployment_id'],
                $deployment['provider'], $deployment['region'], true, $rejected === [] ? 'miss' : 'bypassed_on_fallback',
                $rejected !== [], $failed, $rejected);
        }
        throw new LogicException('No healthy residency-approved deployment.');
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
        return new DeploymentInvocationUsageReceipt($schoolId, $sessionId, $invocationId, $primaryDeploymentId,
            $selectedDeploymentId, $selectedDeploymentId !== null && $selectedDeploymentId !== $primaryDeploymentId,
            $fallbackReason, $promptTokens, $cachedPromptTokens, $completionTokens, $costMinorUnits,
            $certainty, $certainty === 'actual' ? 'capture' : 'reconcile');
    }
}
