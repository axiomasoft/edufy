<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

/** Presentation and opaque credential custody only. Identity is the sole session/principal authority. */
final class AuthController
{
    public function __construct(private readonly IdentityRelay $identity) {}

    public function csrf(Request $request): JsonResponse
    {
        $request->session()->forget('identity_proof');
        $reply = $this->identity->csrf($this->cookie($request));
        $token = $reply?->json('csrf_token');
        if ($reply?->status() !== 200 || ! is_string($token) || preg_match('/^[A-Za-z0-9]{40}$/D', $token) !== 1) {
            return $this->state('unavailable', 503);
        }

        return $this->withCookie(new JsonResponse(['csrf_token' => $token]), $reply);
    }

    public function login(Request $request): JsonResponse
    {
        // A reauthentication attempt must never preserve a previously held proof, even on a lost reply.
        $request->session()->invalidate();
        $email = $request->input('email');
        $password = $request->input('password');
        if (! is_string($email) || ! is_string($password) || strlen($email) > 254 || strlen($password) > 4096
            || $email === '' || $password === '' || $request->query->all() !== [] || array_diff(array_keys($request->all()), ['email', 'password']) !== []) {
            return $this->state('denied', 422);
        }
        $reply = $this->identity->login($this->cookie($request), $this->csrfToken($request), $email, $password);

        return $this->authReply($reply);
    }

    public function session(Request $request): JsonResponse
    {
        $request->session()->forget('identity_proof');

        return $this->authReply($this->identity->session($this->cookie($request)), session: true);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->session()->invalidate();
        $reply = $this->identity->logout($this->cookie($request), $this->csrfToken($request));
        if ($reply?->status() === 200 && $reply->json('status') === 'revoked') {
            return $this->withCookie($this->state('expired', 200), $reply);
        }

        return $this->failure($reply);
    }

    public function exchange(Request $request, string $audience): JsonResponse
    {
        $request->session()->forget('identity_proof');
        // Route selects audience. No actor, role, school, permissions or existing credential is accepted.
        if ($request->all() !== [] || $request->query->all() !== []) {
            return $this->state('denied', 422);
        }
        $cookie = $this->cookie($request);
        if ($cookie === null) {
            return $this->state('expired', 401);
        }
        $reply = $this->identity->exchange($audience, $cookie, $this->csrfToken($request));
        $credential = $reply?->json('data.result.actor_credential');
        $expires = $reply?->json('data.result.expires_at');
        if (! $this->done($reply) || ! is_string($credential) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $credential) !== 1
            || ! $this->future($expires)) {
            return $this->failure($reply);
        }
        $raw = $this->identity->cookie($reply);
        if ($raw === null) {
            return $this->state('unavailable', 503);
        }
        $rotated = Cookie::fromString($raw, true)->getValue();
        // The cookie is opaque and only binds local custody; every use requires online Identity validation.
        $request->session()->regenerate();
        $request->session()->put('identity_proof', ['audience' => $audience, 'credential' => $credential,
            'expires_at' => $expires, 'cookie_hash' => hash('sha256', (string) $rotated)]);

        return $this->withCookie($this->state('authenticated', 200, ['audience' => $audience, 'expires_at' => $expires]), $reply);
    }

    public function current(Request $request, string $audience): JsonResponse
    {
        $proof = $request->session()->get('identity_proof');
        $cookie = $this->cookie($request);
        if (! is_array($proof) || ($proof['audience'] ?? null) !== $audience || $cookie === null
            || ! hash_equals($proof['cookie_hash'] ?? '', hash('sha256', $cookie)) || ! $this->future($proof['expires_at'] ?? null)) {
            $request->session()->forget('identity_proof');

            return $this->state('expired', 401);
        }
        // No exchange/refresh from machine authority here. Validate is the only hop and sends no browser cookie.
        $reply = $this->identity->validate($audience, $proof['credential']);
        $facts = $reply?->json('data.result');
        if (! $this->done($reply) || ! is_array($facts) || ! is_string($facts['account_id'] ?? null)
            || ! Str::isUuid($facts['account_id']) || ! is_int($facts['session_revision'] ?? null)
            || $facts['session_revision'] < 1 || ! is_int($facts['principal_revision'] ?? null)
            || $facts['principal_revision'] < 1 || ! $this->future($facts['expires_at'] ?? null)
            || ($facts['expires_at'] ?? null) !== $proof['expires_at']) {
            $request->session()->forget('identity_proof');

            return $this->failure($reply);
        }

        return $this->state('authenticated', 200, ['account_id' => $facts['account_id'], 'audience' => $audience,
            'expires_at' => $facts['expires_at']]);
    }

    private function authReply(?Response $reply, bool $session = false): JsonResponse
    {
        $account = $reply?->json('account_id');
        $revision = $reply?->json('session_revision');
        if ($reply?->status() === 200 && is_string($account) && Str::isUuid($account)
            && $reply->json('audience') === 'identity' && is_int($revision) && $revision > 0) {
            return $this->withCookie($this->state('authenticated', 200, ['account_id' => $account]), $reply);
        }

        return $this->failure($reply, $session);
    }

    private function failure(?Response $reply, bool $session = false): JsonResponse
    {
        $status = $reply?->status();
        if (in_array($status, [401, 403, 419, 422], true)) {
            return $this->withCookie($this->state($session && $status === 401 ? 'expired' : 'denied', $status), $reply, required: false);
        }

        // Pending, unknown, malformed, redirect and lost replies are never authenticated or retried.
        return $this->state('unavailable', 503);
    }

    private function done(?Response $reply): bool
    {
        return $reply?->status() === 200 && $reply->json('status') === 'done'
            && $reply->json('outcome') === null && $reply->json('error') === null;
    }

    private function future(mixed $expires): bool
    {
        if (! is_string($expires) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $expires) !== 1) {
            return false;
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d\TH:i:s\Z', $expires, 'UTC');

            return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $expires && $date->greaterThan(now());
        } catch (Throwable) {
            return false;
        }
    }

    private function withCookie(JsonResponse $response, ?Response $reply, bool $required = true): JsonResponse
    {
        $cookie = $this->identity->cookie($reply);
        if ($cookie === null) {
            return $required ? $this->state('unavailable', 503) : $response;
        }
        $response->headers->set('Set-Cookie', $cookie, false);

        return $response;
    }

    private function cookie(Request $request): ?string
    {
        $cookie = $request->cookies->get('identity_session');

        return is_string($cookie) && $cookie !== '' ? $cookie : null;
    }

    private function csrfToken(Request $request): ?string
    {
        $csrf = $request->header('X-CSRF-TOKEN');

        return is_string($csrf) ? $csrf : null;
    }

    private function state(string $state, int $status, array $facts = []): JsonResponse
    {
        return new JsonResponse(['state' => $state, ...$facts], $status);
    }
}
