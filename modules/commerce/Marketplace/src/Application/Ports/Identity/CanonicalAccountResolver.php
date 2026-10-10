<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/CanonicalAccountResolver (owner: identity). assertWritable is K1 (B2.2); effectiveId and historyIds stay fail-closed. */
interface CanonicalAccountResolver
{
    public function effectiveId(string $userId): string;

    /** Historical subject IDs only; never an authorization, consent or balance union.
     * @return list<string>
     */
    public function historyIds(string $userId): array;

    /** Must be called inside the owning write transaction; holds a shared row lock. */
    public function assertWritable(string $userId): void;
}
