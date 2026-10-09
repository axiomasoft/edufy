<?php

declare(strict_types=1);
use App\Runtime\HealthController;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Log\Context\ContextServiceProvider;
use Illuminate\Log\LogServiceProvider;
use Illuminate\Routing\RoutingServiceProvider;

// A minimal real Laravel composition exercises the cache protocol, not owners.
$source = dirname(__DIR__, 4);
require_once $source.'/bootstrap/runtime.php';
require $source.'/vendor/autoload.php';
$root = $source.'/storage/hybrid/a2-tooling/cache-fixture-'.bin2hex(random_bytes(5));
foreach (['bootstrap', 'runtime', 'vendor', 'app/Runtime', 'routes', 'config'] as $path) {
    mkdir($root.'/'.$path, 0700, recursive: true);
}
$files = [];
$copy = static function (string $relative) use ($source, $root, &$files): void {
    $parent = dirname($root.'/'.$relative);
    if (! is_dir($parent)) {
        mkdir($parent, 0700, recursive: true);
    }
    copy($source.'/'.$relative, $root.'/'.$relative);
    $files[$relative] = hash_file('sha256', $root.'/'.$relative);
};
foreach (['bootstrap/runtime.php', 'bootstrap/app.php', 'app/Runtime/CacheIdentity.php'] as $path) {
    $copy($path);
}
file_put_contents($root.'/vendor/autoload.php', '<?php return require '.var_export($source.'/vendor/autoload.php', true).';');
file_put_contents($root.'/routes/health.php', '<?php Illuminate\\Support\\Facades\\Route::get("up", [App\\Runtime\\HealthController::class, "__invoke"])->name("runtime.up");');
file_put_contents($root.'/config/app.php', '<?php return ["env"=>"testing", "key"=>"base64:'.base64_encode(str_repeat('x', 32)).'"];');
$providers = [
    EventServiceProvider::class => 'base', LogServiceProvider::class => 'base',
    ContextServiceProvider::class => 'base', RoutingServiceProvider::class => 'base',
    FilesystemServiceProvider::class => 'configured',
    Illuminate\Foundation\Support\Providers\EventServiceProvider::class => 'boot',
    RouteServiceProvider::class => 'boot',
];
$records = [];
foreach ($providers as $class => $mode) {
    $id = 'fixture.provider.'.count($records);
    $records[$id] = ['id' => $id, 'kind' => 'provider', 'target' => $class, 'provider' => $class, 'registration_mode' => $mode, 'processes' => ['http'], 'disposition' => 'active', 'capability' => null];
}
$records['fixture.config'] = ['id' => 'fixture.config', 'kind' => 'config', 'target' => 'app', 'path' => 'config/app.php', 'processes' => ['http'], 'disposition' => 'active', 'capability' => null];
$configPaths = ['config/app.php'];
foreach (['session', 'cache', 'filesystems', 'logging'] as $name) {
    $path = 'config/'.$name.'.php';
    $copy($path);
    $id = 'fixture.config.'.$name;
    $records[$id] = ['id' => $id, 'kind' => 'config', 'target' => $name, 'path' => $path, 'processes' => ['http'], 'disposition' => 'active', 'capability' => null];
    $configPaths[] = $path;
}
$records['fixture.route'] = ['id' => 'fixture.route', 'kind' => 'route', 'provider' => RouteServiceProvider::class, 'target' => 'runtime.up', 'action' => HealthController::class.'@__invoke', 'uri' => 'up', 'methods' => ['GET', 'HEAD'], 'path' => 'routes/health.php', 'processes' => ['http'], 'disposition' => 'active', 'capability' => null];
$process = ['providers' => array_keys($providers), 'packages' => [], 'aliases' => (object) [], 'config' => $configPaths, 'records' => array_keys($records), 'migration_paths' => []];
$composition = ['schema_version' => 1, 'profiles' => ['admin' => ['modules' => [], 'processes' => ['http' => $process]]], 'records' => $records];
file_put_contents($root.'/runtime/composition.json', json_encode($composition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
foreach (['vendor/autoload.php', 'routes/health.php', 'config/app.php', 'runtime/composition.json'] as $path) {
    $files[$path] = hash_file('sha256', $root.'/'.$path);
}
$processDigest = hash('sha256', edufy_runtime_canonical(['process' => $process, 'records' => $records]));
$artifact = ['schema_version' => 1, 'runtime' => 'admin', 'allowed_processes' => ['http'], 'revision' => str_repeat('a', 40), 'composition_path' => 'runtime/composition.json', 'composition_sha256' => $files['runtime/composition.json'], 'process_composition_sha256' => ['http' => $processDigest], 'files' => $files];
file_put_contents($root.'/artifact.json', json_encode($artifact, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
putenv('APP_RUNTIME=admin');
putenv('APP_PROCESS=http');
$run = static function (array $command): string {
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException($out.$error);
    }

    return $out;
};
try {
    $code = 'require '.var_export($root.'/bootstrap/runtime.php', true).'; edufy_runtime_preflight('.var_export($root, true).'); require '.var_export($root.'/vendor/autoload.php', true).'; $app=require '.var_export($root.'/bootstrap/app.php', true).'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo json_encode(["cached"=>$app->configurationIsCached(),"routes"=>count($app["router"]->getRoutes()),"providers"=>array_keys($app->getLoadedProviders()),"paths"=>[$app->storagePath(),$app["config"]->get("session.files"),$app["config"]->get("cache.stores.file.path"),$app["config"]->get("filesystems.disks.local.root"),$app["config"]->get("logging.channels.single.path")]]);';
    $cold = json_decode($run([PHP_BINARY, '-r', $code]), true, flags: JSON_THROW_ON_ERROR);
    // Cold package/service metadata is a different disposable test generation.
    $parent = $root.'/storage/runtimes/admin/http/'.str_repeat('a', 40).'/'.$processDigest;
    foreach (new FilesystemIterator($parent.'/bootstrap', FilesystemIterator::SKIP_DOTS) as $file) {
        unlink($file->getPathname());
    }
    rmdir($parent.'/bootstrap');
    $generation = 'fixture';
    foreach (['packages', 'config', 'routes', 'events', 'seal'] as $operation) {
        $run([PHP_BINARY, $source.'/scripts/hybrid/composer-runtime-hook.php', '--artifact='.$root, '--generation='.$generation, '--operation='.$operation]);
    }
    rename($parent.'/build-fixture/bootstrap', $parent.'/bootstrap');
    $actual = json_decode($run([PHP_BINARY, '-r', $code]), true, flags: JSON_THROW_ON_ERROR);
    if ($actual['cached'] !== true || $actual['routes'] !== 1) {
        throw new RuntimeException('Cached framework bundle did not roundtrip');
    }
    if ($cold['cached'] !== false || $cold['paths'] !== $actual['paths'] || str_contains(json_encode($actual['paths']), 'build-fixture')) {
        throw new RuntimeException('Cache compilation changed serving storage paths');
    }
    echo json_encode(['scope' => 'framework_cache_bundle_not_owner_matrix', 'php' => PHP_VERSION, 'cached_routes' => $actual['routes'], 'cache_files' => 5, 'provider_count' => count($actual['providers']), 'stable_storage_paths' => count($actual['paths'])], JSON_THROW_ON_ERROR)."\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isDir() && ! $entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($root);
}
