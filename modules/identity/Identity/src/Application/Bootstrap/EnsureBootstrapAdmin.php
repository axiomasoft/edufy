<?php

declare(strict_types=1);

namespace Identity\Application\Bootstrap;

use Identity\Contracts\BootstrapAdmin;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use SensitiveParameter;

final readonly class EnsureBootstrapAdmin implements BootstrapAdmin
{
    public function ensure(string $email, #[SensitiveParameter] string $credential): string
    {
        $email = mb_strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($credential) < 12) {
            throw new RuntimeException('Bootstrap requires a valid admin email and a credential of at least 12 characters.');
        }

        $existing = User::query()->where('email', $email)->first();
        if ($existing !== null) {
            if (! $existing->is_platform_admin) {
                throw new RuntimeException('Existing account cannot be promoted by bootstrap.');
            }

            return $existing->id;
        }

        if (User::query()->where('is_platform_admin', true)->exists()) {
            throw new RuntimeException('A platform administrator already exists; bootstrap cannot create another.');
        }

        $user = User::query()->create([
            'name' => strstr($email, '@', true) ?: 'Administrator',
            'email' => $email,
            'password' => Hash::make($credential),
            'is_platform_admin' => true,
        ]);

        return $user->id;
    }
}
