<?php

declare(strict_types=1);

namespace App\Auth;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthResponses
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('student.auth_enabled')) {
            return new JsonResponse(['state' => 'unavailable'], 503, ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
        }
        // Also covers thrown CSRF/HTTP errors: render them inside the storage boundary.
        try {
            $response = $next($request);
        } catch (\Throwable $error) {
            $response = new JsonResponse(['state' => 'unavailable'], 503);
        }
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

        return $response;
    }
}
