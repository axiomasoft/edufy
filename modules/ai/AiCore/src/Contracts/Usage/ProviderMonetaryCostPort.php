<?php

declare(strict_types=1);

namespace AiCore\Contracts\Usage;

/**
 * Stub port boundary for external billium / provider monetary cost reconciliation (I22 M8).
 *
 * Production binds UnavailableProviderMonetaryCost until external billium integration is wired.
 */
interface ProviderMonetaryCostPort
{
    /**
     * @return array{
     *     status: string,
     *     amount: ?string,
     *     currency: ?string,
     *     basis: ?string
     * }
     */
    public function resolveExecutionMonetaryCost(
        string $schoolId,
        string $executionId,
        ?string $model,
        int $tokensIn,
        int $tokensOut,
    ): array;
}
