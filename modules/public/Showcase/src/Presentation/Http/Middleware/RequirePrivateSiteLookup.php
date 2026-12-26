<?php

declare(strict_types=1);

namespace Showcase\Presentation\Http\Middleware;

use Closure;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequirePrivateSiteLookup
{
    public function handle(Request $request, Closure $next): Response
    {
        ServiceCatalog::requireCapability('public.showcase.private_site_lookup');

        return $next($request);
    }
}
