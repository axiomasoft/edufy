<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\AccountReader;

/** A2.4: identity capability is not available in the commerce service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityAccountReader implements AccountReader
{
    public function notificationRecipientIds(array $userIds): array
    {
        throw new CapabilityUnavailable('commerce.identity.account_reader.notificationRecipientIds', 'identity', 'pending:B2.1');
    }

    public function exists(string $userId): bool
    {
        throw new CapabilityUnavailable('commerce.identity.account_reader.exists', 'identity', 'pending:B2.1');
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        throw new CapabilityUnavailable('commerce.identity.account_reader.isPlatformAdministrator', 'identity', 'pending:B2.1');
    }
}
