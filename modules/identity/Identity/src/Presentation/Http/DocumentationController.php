<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Identity\Contracts\AccountReader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class DocumentationController
{
    private const array FORM_HEADERS = [
        'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; style-src 'unsafe-inline'",
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(private IdentityBrowserSession $sessions) {}

    public function show(Request $request, AccountReader $accounts, PrivateDocumentation $site, string $path = ''): Response
    {
        $session = $this->sessions->current($request);
        if ($session === null) {
            return new RedirectResponse(
                '/documentation/login?next='.rawurlencode($this->destination($request->getPathInfo())),
                302,
                ['Cache-Control' => 'private, no-store'],
            );
        }
        if (! $accounts->isPlatformAdministrator($session->account_id)) {
            return response('Access requires a platform administrator account.', 403, ['Cache-Control' => 'private, no-store']);
        }

        return $site->read($path);
    }

    public function form(Request $request): Response
    {
        return $this->loginForm($this->destination($request->input('next')));
    }

    public function login(Request $request): Response
    {
        $next = $this->destination($request->input('next'));
        $email = $request->input('email');
        $password = $request->input('password');
        if (! is_string($email) || ! is_string($password) || $email === '' || $password === ''
            || $this->sessions->open($request, $email, $password) === null) {
            return $this->loginForm($next, true);
        }

        return new RedirectResponse($next, 303);
    }

    public function logoutForm(): Response
    {
        return response()->view('identity::documentation-session', ['logout' => true], 200, self::FORM_HEADERS);
    }

    public function logout(Request $request): Response
    {
        $this->sessions->close($request);

        return new RedirectResponse('/documentation/login', 303);
    }

    private function loginForm(string $next, bool $failed = false): Response
    {
        return response()->view('identity::documentation-session', ['logout' => false, 'next' => $next, 'failed' => $failed],
            $failed ? 401 : 200, self::FORM_HEADERS);
    }

    private function destination(mixed $next): string
    {
        if (! is_string($next) || ! str_starts_with($next, '/documentation/')) {
            return '/documentation/';
        }
        $path = substr($next, strlen('/documentation/'));
        $path = str_ends_with($path, '/') ? substr($path, 0, -1) : $path;

        return PrivateDocumentation::safePath($path) && ! in_array($path, ['login', 'logout'], true) ? $next : '/documentation/';
    }
}
