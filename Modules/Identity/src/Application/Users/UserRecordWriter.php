<?php

declare(strict_types=1);

namespace Identity\Application\Users;

use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final readonly class UserRecordWriter
{
    public function firstOrCreateByEmail(string $email, string $name): string
    {
        $user = User::query()->firstOrCreate(
            attributes: ['email' => $email],
            values: ['name' => $name, 'password' => Hash::make(Str::random(64))],
        );

        return $user->id;
    }

    public function ensureErasureTombstone(string $tombstoneId): void
    {
        if (User::withTrashed()->whereKey($tombstoneId)->exists()) {
            return;
        }

        User::query()->forceCreate([
            'id' => $tombstoneId,
            'name' => '',
            'email' => 'erased+'.$tombstoneId.'@invalid.example',
            'password' => Hash::make(Str::random(40)),
            'is_platform_admin' => false,
            'locale' => 'en',
            'deleted_at' => now(),
        ]);
    }
}
