<?php

declare(strict_types=1);

try {
    // Explicit build entrypoint. Composer must never invoke Laravel's global hooks.
    $options = getopt('', ['artifact:', 'generation:', 'operation:']);
    $root = $options['artifact'] ?? null;
    $generation = $options['generation'] ?? null;
    $operation = $options['operation'] ?? null;
    if (! is_string($root) || ! is_string($generation) || ! in_array($operation, ['packages', 'config', 'routes', 'events', 'seal'], true)) {
        fwrite(STDERR, "Required: --artifact=PATH --generation=ID --operation=packages|config|routes|events|seal\n");
        exit(2);
    }
    $root = realpath($root);
    if ($root === false || ! is_file($root.'/artifact.json')) {
        throw new RuntimeException('Explicit artifact root does not exist.');
    }
    define('EDUFY_RUNTIME_CONTEXT', 'build');
    define('EDUFY_RUNTIME_BUILD_GENERATION', $generation);
    require_once $root.'/bootstrap/runtime.php';
    $receipt = edufy_runtime_preflight($root);
    require $root.'/vendor/autoload.php';
    $selection = App\Runtime\RuntimeSelection::fromReceipt($receipt);
    $composition = new App\Runtime\CompositionManifest($selection);
    $cache = new App\Runtime\CacheIdentity($receipt);
    if ($operation === 'packages') {
        (new App\Runtime\ClosedPackageManifest($composition, $cache))->build();
    } elseif ($operation === 'seal') {
        $cache->seal(hasRoutes: $composition->records('route') !== []);
    } else {
        $application = require $root.'/bootstrap/app.php';
        $application->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $class = match ($operation) {
            'config' => App\Runtime\CompileConfigCache::class,
            'routes' => App\Runtime\CompileRouteCache::class,
            'events' => App\Runtime\CompileEventCache::class,
        };
        $command = $application->make($class);
        $command->setLaravel($application);
        $command->handle();
    }
    echo json_encode(['operation' => $operation, 'runtime' => $selection->runtime(), 'process' => $selection->process(), 'cache_root' => $cache->root()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
