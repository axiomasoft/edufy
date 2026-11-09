<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Carbon\CarbonImmutable;
use Identity\Contracts\AccountRetentionClock;
use Identity\Domain\Models\User;

final readonly class AccountRetentionClockReader implements AccountRetentionClock
{
    public function deletedAt(string $accountId): ?CarbonImmutable
    {
        $user = User::withTrashed()->whereKey($accountId)->sharedLock()->first();

        return $user?->deleted_at === null ? null : CarbonImmutable::parse($user->deleted_at);
    }
}
