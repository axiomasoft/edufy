<?php

declare(strict_types=1);

namespace Showcase\Http\Middleware;

use App\Runtime\CompositionManifest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequirePrivateSiteLookup
{
    public function handle(Request $request, Closure $next): Response
    {
        app(CompositionManifest::class)->requireCapability('public.showcase.private_site_lookup');

        return $next($request);
    }
}
