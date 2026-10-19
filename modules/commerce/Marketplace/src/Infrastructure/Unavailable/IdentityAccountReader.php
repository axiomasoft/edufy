<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\AccountReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityAccountReader implements AccountReader
{
    public function notificationRecipientIds(array $userIds): array
    {
        throw new CapabilityUnavailable('commerce.identity.account_reader.notificationRecipientIds', 'identity', 'pending:commerce.identity.account_reader.notificationRecipientIds');
    }

    public function exists(string $userId): bool
    {
        throw new CapabilityUnavailable('commerce.identity.account_reader.exists', 'identity', 'pending:commerce.identity.account_reader.exists');
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        throw new CapabilityUnavailable('commerce.identity.account_reader.isPlatformAdministrator', 'identity', 'pending:commerce.identity.account_reader.isPlatformAdministrator');
    }
}
