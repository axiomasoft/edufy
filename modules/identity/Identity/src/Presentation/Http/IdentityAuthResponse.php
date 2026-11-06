<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Cookie, CSRF and principal facts are current authority; neither successes nor refusals may be stored. */
final class IdentityAuthResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
