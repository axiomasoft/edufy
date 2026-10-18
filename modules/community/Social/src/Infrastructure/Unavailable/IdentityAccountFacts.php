<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Application\Ports\Identity\AccountFacts;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityAccountFacts implements AccountFacts
{
    public function exists(string $userId): bool
    {
        throw new CapabilityUnavailable('community.identity.account_facts.exists', 'identity', 'pending:community.identity.account_facts.exists');
    }
}
