<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Http\Client\Response;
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

    private function envelope(string $audience, #[SensitiveParameter] ?string $credential = null): array
    {
        if (! in_array($audience, ['community', 'ai'], true)) {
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
