<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Platform\Contracts\AccountRetentionClock;

/**
 * Review F2c: the port is platform's own (Platform\Contracts); its data (account deletion evidence) comes from identity over a
 * contract that is not declared yet — decision_needed, pending:B4.2. Fails closed before any SQL/IO, never "live account".
 */
final class UnavailableAccountRetentionClock implements AccountRetentionClock
{
    public function deletedAt(string $accountId): never
    {
        throw new CapabilityUnavailable('platform.account_retention_clock.deleted_at', 'platform', 'pending:B4.2');
    }
}
