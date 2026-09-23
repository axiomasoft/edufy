<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Identity\Contracts\AccountReader;
use Identity\Domain\Models\User;

final readonly class AccountEloquentReader implements AccountReader
{
    public function exists(string $userId): bool
    {
        return User::query()->whereKey($userId)->exists();
    }
}
