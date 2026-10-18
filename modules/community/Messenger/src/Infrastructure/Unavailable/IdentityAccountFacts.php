<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Identity\AccountFacts;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityAccountFacts implements AccountFacts
{
    public function birthDate(string $userId): ?string
    {
        throw new CapabilityUnavailable('community.identity.account_facts.birthDate', 'identity', 'pending:community.identity.account_facts.birthDate');
    }
}
