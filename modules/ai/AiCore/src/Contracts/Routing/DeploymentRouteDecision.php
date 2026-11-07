<?php

declare(strict_types=1);

namespace AiCore\Contracts\Routing;

final readonly class DeploymentRouteDecision
{
    /**
     * @param  list<string>  $rejectedDeployments
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $schoolId,
        public string $sessionId,
        public string $invocationId,
        public string $selectedDeploymentId,
        public string $provider,
        public string $region,
        public bool $residencyCompliant,
        public string $cacheStatus,
        public bool $usedFallback,
        public ?string $fallbackFromDeploymentId = null,
        public array $rejectedDeployments = [],
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
