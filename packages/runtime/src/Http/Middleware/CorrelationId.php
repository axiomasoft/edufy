<?php

declare(strict_types=1);

namespace Edufy\Runtime\Http\Middleware;

use Closure;
use Edufy\Runtime\Logging\CorrelationContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Accepts a uuid X-Correlation-Id (otherwise generates one) and echoes it on the response. */
final readonly class CorrelationId
{
    public const string HEADER = 'X-Correlation-Id';

    public function __construct(private CorrelationContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $id = $this->context->adopt($request->headers->get(self::HEADER), $request->headers->get('traceparent'));
        try {
            $response = $next($request);
            $response->headers->set(self::HEADER, $id);

            if (! $response->headers->has('traceparent') && $this->context->traceparent() !== null) {
                $response->headers->set('traceparent', $this->context->traceparent());
            }

            return $response;
        } finally {
            $this->context->clear();
        }
    }
}
