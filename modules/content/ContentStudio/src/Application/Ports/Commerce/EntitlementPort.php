<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/EntitlementPort (owner: commerce); requires the owning protocol configuration. */
interface EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool;

    public function creditGrant(string $schoolId): ?string;
}
