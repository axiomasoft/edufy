<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Carbon\CarbonImmutable;

interface AccountRetentionClock
{
    /** Null means live account, unknown subject or unavailable deletion evidence. */
    public function deletedAt(string $accountId): ?CarbonImmutable;
}
