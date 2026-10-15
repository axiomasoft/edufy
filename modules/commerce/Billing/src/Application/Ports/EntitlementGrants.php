<?php

declare(strict_types=1);

namespace Billing\Application\Ports;

/** C4.1: commerce-owned entitlement read (bil_credit_accounts → bil_entitlements) at call time. */
interface EntitlementGrants
{
    /** Explicit grant of the feature for the school's credit account; null when the school has no account or no row. */
    public function grantFor(string $schoolId, string $featureCode): ?bool;
}
