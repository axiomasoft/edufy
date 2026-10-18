<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Unavailable;

use Carbon\CarbonImmutable;
use Platform\Contracts\AccountRetentionClock;
use Platform\Infrastructure\Lifecycle\LocalAccountRetentionClock;

/** @deprecated The provider binds LocalAccountRetentionClock. Kept so older references resolve to the local row. */
final class UnavailableAccountRetentionClock implements AccountRetentionClock
{
    public function deletedAt(string $accountId): ?CarbonImmutable
    {
        return app(LocalAccountRetentionClock::class)->deletedAt(accountId: $accountId);
    }
}
