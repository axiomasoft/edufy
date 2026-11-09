<?php

declare(strict_types=1);

namespace AiCore\Application\Routing;

use AiCore\Contracts\Routing\DeploymentInvocationUsageReceipt;
use AiCore\Contracts\Routing\DeploymentRouteDecision;
use AiCore\Contracts\Routing\MultiDeploymentRoutingPort;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

/**
 * Qualifies multi-provider/deployment routing, prompt/context cache, fallback,
 * and per-invocation usage under host data-residency policies (I47).
 */
final readonly class RouteMultiDeploymentInvocation
{
    public function __construct(
        private MultiDeploymentRoutingPort $routing,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  list<array{deployment_id: string, provider: string, region: string, healthy: bool, residency_approved: bool, cache_namespace?: string}>  $candidateDeployments
     */
    public function route(
        string $schoolId,
        string $sessionId,
        string $invocationId,
        string $taskType,
        string $residencyPolicy,
        string $cacheKey,
        array $candidateDeployments,
        bool $allowFallback = true,
    ): DeploymentRouteDecision {
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('MULTI_DEPLOYMENT_ROUTING_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($candidateDeployments === [] || trim($residencyPolicy) === '') {
            throw new DomainException('MULTI_DEPLOYMENT_ROUTING_INVALID_CANDIDATES');
        }

        return $this->routing->routeInvocation(
            schoolId: $schoolId,
            sessionId: $sessionId,
            invocationId: $invocationId,
            taskType: $taskType,
            residencyPolicy: $residencyPolicy,
            cacheKey: $cacheKey,
            candidateDeployments: $candidateDeployments,
            allowFallback: $allowFallback,
        );
    }

    public function recordUsage(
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
        if (! $this->outsideLocalTransaction()) {
            throw new DomainException('MULTI_DEPLOYMENT_USAGE_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($promptTokens < 0 || $cachedPromptTokens < 0 || $completionTokens < 0 || $costMinorUnits < 0 || $cachedPromptTokens > $promptTokens) {
            throw new DomainException('MULTI_DEPLOYMENT_USAGE_INVALID_COUNTERS');
        }

        return $this->routing->recordFallbackAndUsage(
            schoolId: $schoolId,
            sessionId: $sessionId,
            invocationId: $invocationId,
            primaryDeploymentId: $primaryDeploymentId,
            selectedDeploymentId: $selectedDeploymentId,
            fallbackReason: $fallbackReason,
            promptTokens: $promptTokens,
            cachedPromptTokens: $cachedPromptTokens,
            completionTokens: $completionTokens,
            costMinorUnits: $costMinorUnits,
            certainty: $certainty,
        );
    }

    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
