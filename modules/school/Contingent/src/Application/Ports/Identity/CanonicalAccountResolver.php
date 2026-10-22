<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/CanonicalAccountResolver (owner: identity). assertWritable is K1; historyIds over identity.principal.resolve. */
interface CanonicalAccountResolver
{
    /** Historical subject IDs only; never an authorization, consent or balance union.
     * @return list<string>
     */
    public function historyIds(string $userId): array;

    /** Must be called inside the owning write transaction; holds a shared row lock. */
    public function assertWritable(string $userId): void;
}
