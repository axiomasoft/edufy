<?php

declare(strict_types=1);

namespace Identity\Contracts;

use Carbon\CarbonImmutable;

/** Owner-local account fact; cross-service read protocol is a B2 responsibility. */
interface AccountRetentionClock
{
    public function deletedAt(string $accountId): ?CarbonImmutable;
}
