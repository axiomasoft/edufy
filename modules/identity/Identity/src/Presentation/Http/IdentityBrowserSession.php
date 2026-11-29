<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Application\Sessions\LoginWithPassword;
use Identity\Domain\Models\LoginSession;
use Illuminate\Http\Request;
use SensitiveParameter;

final readonly class IdentityBrowserSession
{
    public function __construct(private IdentitySessionGate $sessions, private LoginWithPassword $login) {}

    public function open(Request $request, string $email, #[SensitiveParameter] string $password): ?LoginSession
    {
        // Regenerating Laravel's cookie does not retire the durable Identity session that issued actor credentials.
        // A login attempt replaces that browser context even when authentication fails and invalidates its cookie.
        $this->sessions->revoke($request->session()->getId());
        $request->session()->regenerate();
        $opened = $this->login->execute(
            email: $email,
            password: $password,
            sessionId: $request->session()->getId(),
            lifetimeMinutes: (int) config('session.lifetime', 120),
        );
        if ($opened === null) {
            $request->session()->invalidate();

            return null;
        }
        $request->session()->put('identity_account_id', $opened->account_id);

        return $opened;
    }

    public function current(Request $request): ?LoginSession
    {
        $account = $request->session()->get('identity_account_id');

        return is_string($account) ? $this->sessions->current($request->session()->getId(), $account) : null;
    }

    public function close(Request $request): void
    {
        $this->sessions->revoke($request->session()->getId());
        $request->session()->invalidate();
    }
}
