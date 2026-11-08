<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Usage\ProviderMonetaryCostPort;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Fail-closed default stub for external billium / provider monetary pricing.
 */
final class UnavailableProviderMonetaryCost implements ProviderMonetaryCostPort
{
    public function resolveExecutionMonetaryCost(
        string $schoolId,
        string $executionId,
        ?string $model,
        int $tokensIn,
        int $tokensOut,
    ): array {
        throw new CapabilityUnavailable(
            'ai.usage.provider_monetary_cost.resolveExecutionMonetaryCost',
            'commerce',
            'billium_integration_pending',
        );
    }
}
