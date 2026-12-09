<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\StaffIdentityRelay;
use Closure;
use Edufy\Wire\Client\CallContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AdminSessionAuthMiddleware
{
    public function __construct(private StaffIdentityRelay $relay) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cookie = $request->cookies->get('identity_session');
        $csrf = $request->headers->get('X-CSRF-TOKEN');
        abort_unless(is_string($cookie) && preg_match('/^[A-Za-z0-9%+\/=._~-]{1,8192}$/D', $cookie) === 1
            && is_string($csrf) && preg_match('/^[A-Za-z0-9]{1,256}$/D', $csrf) === 1, 401);

        $request->attributes->set('admin.account', $this->relay->sessionAccount($cookie));
        $request->attributes->set('admin.session', [$cookie, $csrf]);
        $request->attributes->set('admin.correlation', CallContext::uuid());

        try {
            return $next($request);
        } finally {
            $request->attributes->remove('admin.session');
            $request->attributes->remove('admin.call');
        }
    }
}
