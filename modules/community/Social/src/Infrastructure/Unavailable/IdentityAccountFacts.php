<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Application\Ports\Identity\AccountFacts;

/** A2.5: identity capability is not available in the community service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityAccountFacts implements AccountFacts
{
    public function exists(string $userId): bool
    {
        throw new CapabilityUnavailable('community.identity.account_facts.exists', 'identity', 'pending:community.identity.account_facts.exists');
    }
}
