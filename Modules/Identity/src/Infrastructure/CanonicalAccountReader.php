<?php

declare(strict_types=1);

namespace Identity\Infrastructure;

use DomainException;
use Identity\Contracts\CanonicalAccountResolver;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class CanonicalAccountReader implements CanonicalAccountResolver
{
    public function effectiveId(string $userId): string
    {
        $user = User::query()->findOrFail($userId);
        $id = $user->merged_into_id ?? $user->id;
        if (! User::query()->whereKey($id)->whereNull('merged_into_id')->exists()) {
            throw new DomainException('Canonical account is unavailable.');
        }

        return $id;
    }

    public function historyIds(string $userId): array
    {
        $id = $this->effectiveId($userId);

        return array_values(User::withTrashed()->where('id', $id)->orWhere('merged_into_id', $id)
            ->orderBy('id')->get()->map(fn (User $user): string => $user->id)->all());
    }

    public function assertWritable(string $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Canonical account guard requires a transaction.');
        }
        $user = User::query()->whereKey($userId)->sharedLock()->firstOrFail();
        if ($user->merged_into_id !== null) {
            throw new DomainException('New references to an account alias are forbidden.');
        }
    }
}
