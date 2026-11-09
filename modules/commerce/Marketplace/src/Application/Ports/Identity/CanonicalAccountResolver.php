<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/CanonicalAccountResolver (owner: identity). assertWritable is K1; effectiveId reads identity.principal.resolve (outside transactions). */
interface CanonicalAccountResolver
{
    public function effectiveId(string $userId): string;

    /** Must be called inside the owning write transaction; holds a shared row lock. */
    public function assertWritable(string $userId): void;
}
