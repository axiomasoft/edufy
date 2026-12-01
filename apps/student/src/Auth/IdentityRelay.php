<?php

declare(strict_types=1);

namespace App\Auth;

use App\Workspace\StudentActorProof;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

/** Fixed Identity operations only. No browser URL, bearer, actor, headers or arbitrary cookie jar is accepted. */
final class IdentityRelay
{
    public function csrf(?string $cookie): ?Response
    {
        return $this->send('GET', '/identity/csrf', [], $cookie);
    }

    public function login(?string $cookie, ?string $csrf, string $email, #[SensitiveParameter] string $password): ?Response
    {
        return $this->send('POST', '/identity/login', ['email' => $email, 'password' => $password], $cookie, $csrf);
    }

    public function logout(?string $cookie, ?string $csrf): ?Response
    {
        return $this->send('POST', '/identity/logout', [], $cookie, $csrf);
    }

    public function session(?string $cookie): ?Response
    {
        return $this->send('GET', '/identity/session', [], $cookie);
    }

    public function exchange(string $audience, ?string $cookie, ?string $csrf): ?Response
    {
        return $this->send('POST', '/internal/v1/principals/exchange', $this->envelope($audience), $cookie, $csrf, true);
    }

    public function validate(string $audience, #[SensitiveParameter] string $credential): ?Response
    {
        return $this->send('POST', '/internal/v1/principals/validate', $this->envelope($audience, $credential), machine: true);
    }

    public function handle(Request $request, \Closure $next): \Symfony\Component\HttpFoundation\Response
    {
        $response = $next($request);
        $cookie = $request->attributes->get('student.identity_cookie');
        if ($cookie instanceof Cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    /** Obtain an audience-specific proof from the current browser session. */
    public function principal(Request $request, string $audience): StudentActorProof
    {
        $cached = $request->attributes->get('student.principal.'.$audience);
        if ($cached instanceof StudentActorProof) {
            return $cached;
        }
        $cookie = $request->attributes->get('student.identity_session', $request->cookies->get('identity_session'));
        if (! is_string($cookie) || $cookie === '') {
            throw new HttpException(401);
        }

        $issued = $this->exchange($audience, $cookie, $request->header('X-CSRF-TOKEN'));
        $credential = $issued?->json('data.result.actor_credential');
        if ($issued?->status() !== 200 || $issued->json('status') !== 'done'
            || ! is_string($credential) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $credential) !== 1) {
            throw new HttpException(self::principalFailure($issued));
        }
        $raw = $this->cookie($issued);
        if ($raw === null) {
            throw new HttpException(503);
        }
        $rotated = Cookie::fromString($raw, true);
        $cookieHash = hash('sha256', (string) $rotated->getValue());
        $request->attributes->set('student.identity_session', $rotated->getValue());
        $request->attributes->set('student.identity_cookie', $rotated);
        $workspaceProof = $request->session()->get('identity_proof');
        if (is_array($workspaceProof) && ($workspaceProof['cookie_hash'] ?? null) === hash('sha256', $cookie)) {
            $request->session()->put('identity_proof', [...$workspaceProof, 'cookie_hash' => $cookieHash]);
        }

        $validated = $this->validate($audience, $credential);
        $facts = $validated?->json('data.result');
        if ($validated?->status() !== 200 || $validated->json('status') !== 'done'
            || ! is_array($facts) || ! is_string($facts['account_id'] ?? null) || ! Str::isUuid($facts['account_id'])
            || ! is_int($facts['session_revision'] ?? null) || $facts['session_revision'] < 1
            || ! is_int($facts['principal_revision'] ?? null) || $facts['principal_revision'] < 1
            || ! is_string($facts['expires_at'] ?? null) || $facts['expires_at'] !== $issued->json('data.result.expires_at')
            || strtotime($facts['expires_at']) <= now()->getTimestamp()) {
            throw new HttpException(self::principalFailure($validated));
        }

        $proof = new StudentActorProof($audience, $credential, $facts['expires_at'], $cookieHash, $facts['account_id']);
        $request->attributes->set('student.principal.'.$audience, $proof);

        return $proof;
    }

    private static function principalFailure(?Response $response): int
    {
        $status = $response?->status();

        return in_array($status, [401, 403, 419, 422], true) ? $status : 503;
    }

    private function envelope(string $audience, #[SensitiveParameter] ?string $credential = null): array
    {
        if (! in_array($audience, ['community', 'ai', 'commerce', 'school', 'identity'], true)) {
            throw new \InvalidArgumentException('Unsupported student audience.');
        }

        return ['operation_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'causation_id' => null, 'actor_credential' => $credential, 'reason' => null,
            'scope' => ['type' => 'platform', 'owner' => 'identity', 'id' => null,
                'purpose' => $credential === null ? 'principals.exchange' : 'principals.validate'],
            'payload' => ['audience' => $audience]];
    }

    private function send(string $method, string $path, #[SensitiveParameter] array $payload,
        #[SensitiveParameter] ?string $cookie = null, #[SensitiveParameter] ?string $csrf = null, bool $machine = false): ?Response
    {
        $url = config('student.identity_url');
        $parts = is_string($url) ? parse_url($url) : false;
        // HTTP is only for guarded loopback test fixtures; production requires TLS to Identity.
        $testHttp = app()->environment('testing') && ($parts['scheme'] ?? null) === 'http'
            && ($parts['host'] ?? null) === '127.0.0.1';
        if (! is_array($parts) || (! $testHttp && ($parts['scheme'] ?? null) !== 'https')
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $headers = ['Accept' => 'application/json'];
        if ($cookie !== null && preg_match('/^[A-Za-z0-9%+\/=._~-]{1,8192}$/D', $cookie) === 1) {
            $headers['Cookie'] = 'identity_session='.rawurlencode($cookie);
        }
        if ($csrf !== null && preg_match('/^[A-Za-z0-9]{1,256}$/D', $csrf) === 1) {
            $headers['X-CSRF-TOKEN'] = $csrf;
        }
        if ($machine) {
            $secret = config('student.identity_service_credential');
            if (! is_string($secret) || $secret === '' || preg_match('/[\r\n]/', $secret)) {
                return null;
            }
            $headers['Authorization'] = 'Bearer '.$secret;
        }
        try {
            // No retry, redirects, cookies middleware or transport exception reporting: these contain credentials.
            return Http::withHeaders($headers)->withOptions(['allow_redirects' => false, 'cookies' => false])
                ->connectTimeout(1)->timeout(3)->send($method, rtrim($url, '/').$path,
                    $method === 'GET' ? [] : ['json' => $payload]);
        } catch (Throwable) {
            return null;
        }
    }

    /** Only the Identity cookie may cross back, retaining all security attributes and host-only scope. */
    public function cookie(?Response $response): ?string
    {
        if ($response === null) {
            return null;
        }
        $found = null;
        foreach ($response->headers()['Set-Cookie'] ?? [] as $raw) {
            try {
                $cookie = Cookie::fromString($raw);
            } catch (Throwable) {
                continue;
            }
            if ($cookie->getName() === 'identity_session') {
                if ($found !== null || ! $cookie->isSecure() || ! $cookie->isHttpOnly()
                    || $cookie->getSameSite() !== 'lax' || $cookie->getPath() !== '/' || $cookie->getDomain() !== null) {
                    return null;
                }
                $found = $raw;
            }
        }

        return $found;
    }
}
