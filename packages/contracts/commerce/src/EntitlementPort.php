<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface EntitlementPort
{
    public function isAgentEnabled(string $schoolId, string $agentCode): bool;

    public function creditGrant(string $schoolId): ?string;
}
