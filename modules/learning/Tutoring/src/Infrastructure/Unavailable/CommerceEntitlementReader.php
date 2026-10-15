<?php

declare(strict_types=1);

namespace Tutoring\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Tutoring\Application\Ports\Commerce\EntitlementReader;

/** C3.2: learning is skeleton_not_implemented; no use case calls commerce yet. Every call throws before any SQL/IO. */
final class CommerceEntitlementReader implements EntitlementReader
{
    public function isEntitled(string $accountId, string $productRef): bool
    {
        throw new CapabilityUnavailable('learning.commerce.entitlements.check', 'commerce', 'skeleton_not_implemented');
    }
}
