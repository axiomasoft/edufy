<?php

declare(strict_types=1);

namespace Edufy\Runtime\Http;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Laravel\Http\ContextRequestBoundary;

final readonly class TenantHttpKernelBoundary
{
    /** Optional host binding for a trusted callable(Request): Selection. */
    public const REQUEST_SELECTION_RESOLVER = 'Edufy\\Runtime\\Tenancy\\RequestSelectionResolver';

    private ContextRequestBoundary $boundary;

    public function __construct(Container $app, TenantRuntime $runtime, private Kernel $kernel)
    {
        $this->boundary = new ContextRequestBoundary($runtime, $app, static function (Request $request) use ($app): Selection {
            if ($app->bound(self::REQUEST_SELECTION_RESOLVER)) {
                return $app->make(self::REQUEST_SELECTION_RESOLVER)($request);
            }

            return Selection::central(new ProfileRef('laravel-scoped', 1));
        });
    }

    public function send(Request $request): void
    {
        $this->boundary->send($request, $this->kernel);
    }

    public function handle(Request $request): Response
    {
        return $this->boundary->handle($request, $this->kernel);
    }
}
