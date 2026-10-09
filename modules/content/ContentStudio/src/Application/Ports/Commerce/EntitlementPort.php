<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/EntitlementPort (owner: commerce); disposition pending:C4.1 (A2.5). */
interface EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool;

    public function creditGrant(string $schoolId): ?string;
}
