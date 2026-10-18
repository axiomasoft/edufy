<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Identity\AccountReader;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityAccountReader implements AccountReader
{
    public function notificationRecipientIds(array $userIds): array
    {
        throw new CapabilityUnavailable('notifications.identity.account_reader.notificationRecipientIds', 'identity', 'pending:notifications.identity.account_reader.notificationRecipientIds');
    }

    public function exists(string $userId): bool
    {
        throw new CapabilityUnavailable('notifications.identity.account_reader.exists', 'identity', 'pending:notifications.identity.account_reader.exists');
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        throw new CapabilityUnavailable('notifications.identity.account_reader.isPlatformAdministrator', 'identity', 'pending:notifications.identity.account_reader.isPlatformAdministrator');
    }
}
