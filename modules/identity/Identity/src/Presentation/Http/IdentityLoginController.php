<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Identity\Application\Sessions\IdentityAudience;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Application\Sessions\LoginWithPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Cookie login for the identity audience. CSRF is enforced by IdentityLoginCsrf. actor_id is not read. */
final class IdentityLoginController extends Controller
{
    public function csrf(Request $request): JsonResponse
    {
        $request->session()->regenerateToken();

        return new JsonResponse(['csrf_token' => $request->session()->token()]);
    }

    public function login(Request $request, LoginWithPassword $login, IdentitySessionGate $sessions): JsonResponse
    {
        $email = $request->input('email');
        $password = $request->input('password');
        if (! is_string($email) || ! is_string($password) || $email === '' || $password === '') {
            return new JsonResponse(['message' => 'invalid'], 422);
        }
        // Regenerating Laravel's cookie does not retire the durable Identity session that issued actor credentials.
        // A login attempt replaces that browser context even when authentication fails and invalidates its cookie.
        $sessions->revoke($request->session()->getId());
        $request->session()->regenerate();
        $opened = $login->execute(
            email: $email,
            password: $password,
            sessionId: $request->session()->getId(),
            lifetimeMinutes: (int) config('session.lifetime', 120),
        );
        if ($opened === null) {
            $request->session()->invalidate();

            return new JsonResponse(['message' => 'denied'], 401);
        }
        $request->session()->put('identity_account_id', $opened->account_id);

        return new JsonResponse([
            'account_id' => $opened->account_id,
            'audience' => IdentityAudience::NAME,
            'session_revision' => $opened->revision,
        ]);
    }

    public function logout(Request $request, IdentitySessionGate $sessions): JsonResponse
    {
        $sessions->revoke($request->session()->getId());
        $request->session()->invalidate();

        return new JsonResponse(['status' => 'revoked']);
    }

    public function session(Request $request, IdentitySessionGate $sessions): JsonResponse
    {
        $accountId = $request->session()->get('identity_account_id');
        $current = is_string($accountId) ? $sessions->current($request->session()->getId(), $accountId) : null;
        if ($current === null) {
            return new JsonResponse(['message' => 'denied'], 401);
        }

        return new JsonResponse([
            'account_id' => $current->account_id,
            'audience' => $current->audience,
            'session_revision' => $current->revision,
        ]);
    }
}
