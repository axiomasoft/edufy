<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Identity\Application\Sessions\IdentityAudience;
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

    public function login(Request $request, IdentityBrowserSession $sessions): JsonResponse
    {
        $email = $request->input('email');
        $password = $request->input('password');
        if (! is_string($email) || ! is_string($password) || $email === '' || $password === '') {
            return new JsonResponse(['message' => 'invalid'], 422);
        }
        $opened = $sessions->open($request, $email, $password);
        if ($opened === null) {
            return new JsonResponse(['message' => 'denied'], 401);
        }

        return new JsonResponse([
            'account_id' => $opened->account_id,
            'audience' => IdentityAudience::NAME,
            'session_revision' => $opened->revision,
        ]);
    }

    public function logout(Request $request, IdentityBrowserSession $sessions): JsonResponse
    {
        $sessions->close($request);

        return new JsonResponse(['status' => 'revoked']);
    }

    public function session(Request $request, IdentityBrowserSession $sessions): JsonResponse
    {
        $current = $sessions->current($request);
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
