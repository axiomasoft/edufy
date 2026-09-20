<?php

declare(strict_types=1);

namespace Messenger\Presentation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class BlockPackageRoutes
{
    /** @var list<string> */
    private const BLOCKED_ROUTE_NAMES = [
        'chatom.channels.store',
        'chatom.channels.members.store',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();

        if (is_string($routeName) && in_array($routeName, self::BLOCKED_ROUTE_NAMES, strict: true)) {
            abort(code: Response::HTTP_FORBIDDEN);
        }

        $response = $next($request);
        if (! $response instanceof Response) {
            throw new \LogicException('Messenger middleware must return an HTTP response.');
        }

        return $response;
    }
}
