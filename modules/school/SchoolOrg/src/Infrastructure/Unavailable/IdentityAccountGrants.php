<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\Ports\Identity\AccountGrants;

/** A2.5: identity capability is not available in the school service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityAccountGrants implements AccountGrants
{
    public function isMerged(string $userId): bool
    {
        throw new CapabilityUnavailable('school.identity.account_grants.isMerged', 'identity', 'pending:school.identity.account_grants.isMerged');
    }

    public function grants(string $userId, string $panelId, string $permission): bool
    {
        throw new CapabilityUnavailable('school.identity.account_grants.grants', 'identity', 'pending:school.identity.account_grants.grants');
    }
}
