<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Commerce\EntitlementPort;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class CommerceEntitlementPort implements EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool
    {
        throw new CapabilityUnavailable('content.commerce.entitlement_port.isAgentEnabled', 'commerce', 'pending:content.commerce.entitlement_port.isAgentEnabled');
    }

    public function creditGrant(string $schoolId): ?string
    {
        throw new CapabilityUnavailable('content.commerce.entitlement_port.creditGrant', 'commerce', 'pending:content.commerce.entitlement_port.creditGrant');
    }
}
