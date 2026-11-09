<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** CSRF for the identity cookie flow. Unlike the framework middleware, this is not skipped in tests. */
final class IdentityLoginCsrf
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }
        $token = $request->session()->token();
        $sent = $request->headers->get('X-CSRF-TOKEN');
        if (! is_string($sent)) {
            $input = $request->input('_token');
            $sent = is_string($input) ? $input : null;
        }
        if ($sent === null || ! hash_equals($token, $sent)) {
            abort(419, 'csrf');
        }

        return $next($request);
    }
}
