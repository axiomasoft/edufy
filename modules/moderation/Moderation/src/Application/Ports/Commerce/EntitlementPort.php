<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/EntitlementPort (owner: commerce); owner integration pending. */
interface EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool;

    public function creditGrant(string $schoolId): ?string;
}
