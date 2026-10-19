<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use Identity\Contracts\AccountReader;
use Identity\Contracts\CanonicalAccountResolver;
use Identity\Contracts\PlatformAdministratorDirectory;
use Identity\Domain\Models\User;

final readonly class AccountEloquentReader implements AccountReader, PlatformAdministratorDirectory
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
                $result[] = app(CanonicalAccountResolver::class)->effectiveId($id);
            }
        }

        return array_values(array_unique($result));
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        return User::query()->whereKey($userId)->whereNull('merged_into_id')->where(column: 'is_platform_admin', operator: '=', value: true)->exists();
    }

    public function administratorIds(): array
    {
        return array_values(array_map(
            fn (mixed $id): string => is_string($id) ? $id : throw new \LogicException('Identity administrator ID must be a string.'),
            User::query()->whereNull('merged_into_id')->where('is_platform_admin', true)->orderBy('id')->pluck('id')->all(),
        ));
    }

    public function exists(string $userId): bool
    {
        return User::query()->whereKey($userId)->exists();
    }
}
