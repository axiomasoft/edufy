<?php

declare(strict_types=1);

namespace Tutoring\Application\Ports\Commerce;

/** Consumer port of owner commerce (commerce.entitlements.check): entitlement precedes paid session effects. Unavailable until a use case. */
interface EntitlementReader
{
    public function isEntitled(string $accountId, string $productRef): bool;
}
