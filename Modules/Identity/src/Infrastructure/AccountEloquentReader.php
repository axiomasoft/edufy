<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Identity\Contracts\AccountReader;
use Identity\Domain\Models\User;

final readonly class AccountEloquentReader implements AccountReader
{
    /**
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public function notificationRecipientIds(array $userIds): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 200) as $batch) {
            foreach (User::query()->whereIn('id', $batch)->pluck('id') as $id) {
                if (! is_string($id)) {
                    throw new \LogicException('Identity recipient ID должен быть строкой.');
                }
                $result[] = $id;
            }
        }

        return $result;
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        return User::query()->whereKey($userId)->where(column: 'is_platform_admin', operator: '=', value: true)->exists();
    }

    public function exists(string $userId): bool
    {
        return User::query()->whereKey($userId)->exists();
    }
}
