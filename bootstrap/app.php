<?php

use App\Runtime\CapabilityUnavailable;
use App\Runtime\RuntimeApplication;
use App\Runtime\RuntimeConsoleKernel;
use App\Runtime\RuntimeSelection;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

require_once __DIR__.'/runtime.php';
$selection = RuntimeSelection::fromReceipt(edufy_runtime_preflight(dirname(__DIR__)));
$app = new RuntimeApplication(dirname(__DIR__), $selection);
$builder = new ApplicationBuilder($app);
$app->initializeBuilder($builder, static function (ApplicationBuilder $builder) use ($app): void {
    $builder
    ->withKernels()
    ->withProviders([], withBootstrapProviders: false)
    ->withEvents(discover: false)
    ->withRouting(using: function () use ($app): void {
        // Module route files are loaded by their real providers. Only explicit
        // root route files are handled here; the router admits every declaration.
        $paths = [];
        foreach ($app->composition->records('route') as $record) {
            if (isset($record['path']) && str_starts_with($record['path'], 'routes/')) {
                $paths[$record['path']] = true;
            }
        }
        foreach (array_keys($paths) as $path) {
            require edufy_runtime_path($app->basePath(), $path);
        }
    })
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Error rendering must remain independent of the unavailable template engine.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);
        $exceptions->render(fn (CapabilityUnavailable $exception) => response()->json($exception->envelope(), 503));
    });
$app->singleton(ConsoleKernel::class, RuntimeConsoleKernel::class);
});

return $builder->create();
