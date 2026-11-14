<?php

declare(strict_types=1);

namespace Identity\Application\Sessions;

use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/** Cookie login for the identity audience. The caller-supplied actor id is ignored. */
final readonly class LoginWithPassword
{
    public function __construct(private IdentitySessionGate $sessions) {}

    public function execute(string $email, #[SensitiveParameter] string $password, string $sessionId, int $lifetimeMinutes): ?LoginSession
    {
        $user = User::query()->where('email', $email)->first();
        if ($user === null || ! Hash::check($password, $user->password)) {
            return null;
        }

        return $this->sessions->open($user, $sessionId, $lifetimeMinutes);
    }
}
