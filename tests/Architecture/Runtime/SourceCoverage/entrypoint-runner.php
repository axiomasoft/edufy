<?php

declare(strict_types=1);
use App\Runtime\CapabilityUnavailable;
use App\Runtime\RuntimeApplication;
use App\Runtime\RuntimeConsoleApplication;
use App\Runtime\RuntimeSelection;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// Fixed verifier-owned runner. No code path comes from proof JSON.
$request = json_decode(file_get_contents($argv[2] ?? ''), true, flags: JSON_THROW_ON_ERROR);
$root = realpath($request['root']);
$scratch = realpath($request['scratch']);
if ($root === false || $scratch === false || ! str_starts_with($root.'/', '/app/') || ! str_starts_with($scratch.'/', '/app/storage/hybrid/source-coverage/')) {
    throw new RuntimeException('Unsafe staged subject or scratch root');
}
$composition = $request['composition'];
$runtime = $request['runtime'];
$role = $request['role'];
$requirements = $request['requirements'];
$effects = array_fill_keys(['constructor', 'callback', 'serialize', 'unserialize', 'failed', 'db', 'network', 'dispatch'], 0);
$GLOBALS['source_gate_effects'] = &$effects;
$autoloadAttempts = 0;
$foreignClasses = array_unique(array_merge(...array_values(array_map(static fn ($case) => $case['foreign_classes'], $requirements))));
require $root.'/vendor/autoload.php';
require $root.'/bootstrap/runtime.php';
$loaderTrap = static function (string $class) use (&$autoloadAttempts, $foreignClasses): void {
    foreach ($foreignClasses as $foreign) {
        if ($class === $foreign || str_starts_with($class, explode('\\', $foreign)[0].'\\')) {
            $autoloadAttempts++;
            throw new RuntimeException('Foreign autoload attempted: '.$class);
        }
    }
};
spl_autoload_register($loaderTrap, true, true);

// In-memory construction is permitted only to this fixed test runner, not production.
$selection = new RuntimeSelection([
    'runtime' => $runtime, 'process' => $role, 'revision' => str_repeat('a', 40),
    'composition' => $composition, 'context' => 'test', 'base_path' => $scratch,
    'cache_root' => $scratch.'/bootstrap', 'storage_root' => $scratch.'/storage',
    'artifact_sha256' => str_repeat('0', 64), 'composition_sha256' => hash('sha256', json_encode($composition)),
]);
$app = new RuntimeApplication($scratch, $selection);
$app->instance('config', new Repository(['app' => ['name' => 'source-gate', 'env' => 'testing', 'debug' => false]]));
Facade::setFacadeApplication($app);
$app->register(RoutingServiceProvider::class);
foreach (['db', 'db.connection', DatabaseManager::class] as $abstract) {
    $app->beforeResolving($abstract, static function () use (&$effects): never {
        $effects['db']++;
        throw new RuntimeException('DB access is forbidden during source proof');
    });
}
foreach (['http', Factory::class] as $abstract) {
    $app->beforeResolving($abstract, static function () use (&$effects): never {
        $effects['network']++;
        throw new RuntimeException('HTTP transport is forbidden during source proof');
    });
}
foreach ([Dispatcher::class, 'bus'] as $abstract) {
    $app->beforeResolving($abstract, static function () use (&$effects): never {
        $effects['dispatch']++;
        throw new RuntimeException('Business dispatch is forbidden during source proof');
    });
}
$providers = array_unique(array_map(static fn ($case) => $composition['records'][$case['admission_record_id']]['provider'], $requirements));
foreach ($providers as $provider) {
    $app->register($provider);
}
$app->boot();
$console = $role === 'console' ? new RuntimeConsoleApplication($app, $app['events'], 'source-gate') : null;
$cases = [];
foreach ($requirements as $caseId => $expected) {
    $record = $composition['records'][$expected['admission_record_id']];
    $exception = null;
    try {
        if ($record['kind'] === 'route') {
            $router = $app['router'];
            $routes = array_filter($router->getRoutes()->getRoutes(), static fn ($route) => $route->getAction('runtime_record')['id'] === $record['id']);
            if (count($routes) !== 1) {
                throw new RuntimeException('Provider did not register exact real route');
            }
            $http = Request::create('/'.$record['uri'], $expected['entrypoint']['http_method']);
            $app->instance('request', $http);
            $router->dispatch($http);
        } elseif ($record['kind'] === 'command') {
            $console->run(new ArrayInput(['command' => $record['target']]), new BufferedOutput);
        } else {
            throw new RuntimeException('Unsupported proof mechanism');
        }
    } catch (CapabilityUnavailable $caught) {
        $exception = $caught;
    }
    if (! $exception instanceof CapabilityUnavailable) {
        throw new RuntimeException('Actual framework invocation did not return named unavailable');
    }
    $absentPaths = true;
    foreach ($expected['foreign_paths'] as $path) {
        $absentPaths = $absentPaths && ! file_exists($root.'/'.$path);
    }
    $absentClasses = true;
    foreach ($expected['foreign_classes'] as $class) {
        $absentClasses = $absentClasses && ! class_exists($class, false) && ! interface_exists($class, false) && ! trait_exists($class, false);
    }
    $cases[$caseId] = ['requirement' => $expected, 'outcome' => [
        'exception' => $exception::class, 'envelope' => $exception->envelope(),
        'foreign_source_absent' => $absentPaths, 'foreign_class_absent' => $absentClasses,
        'foreign_autoload_attempts' => $autoloadAttempts, 'effects' => $effects,
    ]];
}
echo json_encode(['cases' => $cases, 'php_version' => PHP_VERSION,
    'observation_limits' => [
        'constructor_callback_serialization_failure' => 'Original route/controller or command is replaced before target construction; fixture sentinels observe original target hooks. No generic PHP opcode interception.',
        'io' => 'Container DB/HTTP/bus traps and offline read-only target helper; direct extension I/O attempts are not universally counted.',
        'supported' => 'Only exact pending bare route/controller and argument-free console command mechanisms. Container/event/job/FSM and alternate scenarios reject.',
    ]], JSON_THROW_ON_ERROR)."\n";
