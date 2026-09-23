<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Identity\Contracts\AccountReader;
use Identity\Domain\Models\User;

final readonly class AccountEloquentReader implements AccountReader
{
    public function isPlatformAdministrator(string $userId): bool
    {
        return User::query()->whereKey($userId)->where(column: 'is_platform_admin', operator: '=', value: true)->exists();
    }

    public function exists(string $userId): bool
    {
        return User::query()->whereKey($userId)->exists();
    }
}
