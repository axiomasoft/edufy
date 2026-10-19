<?php

declare(strict_types=1);

/** Framework mechanism fixture, not an owner artifact or business integration. */
require_once dirname(__DIR__, 4).'/bootstrap/runtime.php';
require dirname(__DIR__, 4).'/vendor/autoload.php';

use App\Runtime\Auth\PrincipalGuard;
use App\Runtime\Auth\UnavailablePrincipalResolver;
use App\Runtime\CapabilityUnavailable;
use App\Runtime\RuntimeApplication;
use App\Runtime\RuntimeConsoleApplication;
use App\Runtime\RuntimeSelection;
use App\Runtime\UnavailableAction;
use App\Runtime\UnavailableCommand;
use Illuminate\Bus\Dispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Config\Repository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Log\Context\ContextServiceProvider;
use Illuminate\Log\LogServiceProvider;
use Illuminate\Queue\SyncQueue;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Routing\RoutingServiceProvider;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use Symfony\Component\Console\Attribute\AsCommand;

final class RuntimeFixtureController
{
    public function show(): string
    {
        return 'fixture';
    }
}
#[AsCommand(name: 'fixture:allowed')]
final class RuntimeAllowedCommand extends Command
{
    protected $signature = 'fixture:allowed';
}
#[AsCommand(name: 'fixture:off-role')]
final class RuntimeOffRoleCommand extends Command
{
    public static int $constructed = 0;

    public function __construct()
    {
        self::$constructed++;
        parent::__construct();
    }
}
final class RuntimeUnexpectedCommand extends Command {}
final class RuntimeQueueSentinel implements ShouldQueue
{
    use Queueable;

    public static int $effects = 0;

    public function __serialize(): array
    {
        self::$effects++;

        return [];
    }

    public function __unserialize(array $data): void
    {
        self::$effects++;
    }

    public function failed(?Throwable $exception): void
    {
        self::$effects++;
    }

    public function handle(): void
    {
        self::$effects++;
    }
}
final class RuntimeFixtureProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('fixture.real.binding', fn () => new stdClass);
    }

    public function boot(): void
    {
        $router = $this->app->make('router');
        $router->get('allowed', [RuntimeFixtureController::class, 'show'])->name('fixture.allowed');
        $router->get('off-role', [RuntimeFixtureController::class, 'show'])->name('fixture.off-role');
        $router->get('pending', ['Foreign\MissingController', 'show'])->name('fixture.pending');
        $router->aliasMiddleware('fixture.alias', RuntimeFixtureController::class);
        $this->app->booted(fn () => $router->get('late', [RuntimeFixtureController::class, 'show'])->name('fixture.late'));
        $this->commands([RuntimeAllowedCommand::class, RuntimeOffRoleCommand::class]);
    }
}

$assertions = 0;
$assert = static function (bool $value, string $message) use (&$assertions): void {
    if (! $value) {
        throw new RuntimeException($message);
    }
    $assertions++;
};
$root = dirname(__DIR__, 4);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Runtime', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $class = 'App\\Runtime\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root.'/app/Runtime/'), -4));
    $assert(class_exists($class) || interface_exists($class), 'Runtime class declaration incompatible: '.$class);
}
$providers = [EventServiceProvider::class, LogServiceProvider::class,
    ContextServiceProvider::class, RoutingServiceProvider::class, RuntimeFixtureProvider::class];
$records = [];
foreach (['allowed' => ['http'], 'off-role' => ['worker'], 'pending' => ['http'], 'late' => ['http']] as $name => $roles) {
    $id = 'fixture.route.'.$name;
    $records[$id] = ['id' => $id, 'kind' => 'route', 'provider' => RuntimeFixtureProvider::class, 'target' => 'fixture.'.$name, 'action' => $name === 'pending' ? 'Foreign\\MissingController@show' : RuntimeFixtureController::class.'@show',
        'uri' => $name, 'methods' => ['GET', 'HEAD'], 'processes' => $roles,
        'disposition' => $name === 'pending' ? 'pending_capability' : 'active', 'capability' => $name === 'pending' ? 'fixture.pending' : null];
}
foreach ([RuntimeAllowedCommand::class => ['fixture:allowed', ['http']], RuntimeOffRoleCommand::class => ['fixture:off-role', ['worker']], 'Foreign\\MissingCommand' => ['fixture:pending', ['http']]] as $class => [$name, $roles]) {
    $id = 'fixture.command.'.$name;
    $records[$id] = ['id' => $id, 'kind' => 'command', 'target' => $name, 'class' => $class, 'processes' => $roles, 'disposition' => str_starts_with($class, 'Foreign\\') ? 'pending_capability' : 'active', 'capability' => str_starts_with($class, 'Foreign\\') ? 'fixture.pending' : null];
}
$records['fixture.middleware'] = ['id' => 'fixture.middleware', 'kind' => 'middleware', 'target' => 'fixture.alias', 'class' => RuntimeFixtureController::class,
    'provider' => RuntimeFixtureProvider::class, 'processes' => ['http'], 'disposition' => 'active', 'capability' => null];
$selectedIds = array_keys(array_filter($records, static fn (array $record): bool => in_array('http', $record['processes'], true)));
$selection = new RuntimeSelection(['base_path' => $root, 'runtime' => 'school', 'process' => 'http', 'revision' => str_repeat('a', 40),
    'composition_sha256' => str_repeat('b', 64), 'artifact_sha256' => str_repeat('c', 64),
    'cache_root' => $root.'/storage/hybrid/a2-tooling/framework-fixture-'.getmypid().'/bootstrap',
    'storage_root' => $root.'/storage/hybrid/a2-tooling/framework-fixture-'.getmypid().'/storage', 'context' => 'test',
    'composition' => ['profiles' => ['school' => ['modules' => [], 'processes' => ['http' => ['providers' => $providers, 'packages' => [], 'aliases' => [], 'records' => $selectedIds, 'config' => [], 'migration_paths' => []]]]], 'records' => $records]]);
$app = new RuntimeApplication($root, $selection);
$app->instance('config', new Repository(['app' => ['env' => 'testing']]));
Facade::setFacadeApplication($app);
$app->register(RuntimeFixtureProvider::class);
$app->boot();
$router = $app->make('router');
$router->getRoutes()->refreshNameLookups();
$assert(count($router->getRoutes()) === 3, 'Off-role route entered active collection or deferred provider scope was lost');
try {
    $router->get('allowed', [RuntimeFixtureController::class, 'show']);
    throw new LogicException('Wrong provider admitted declared route');
} catch (RuntimeException $exception) {
    $assert(true, 'Wrong route provider denied');
}
try {
    $router->aliasMiddleware('fixture.alias', RuntimeFixtureController::class);
    throw new LogicException('Wrong provider admitted declared middleware');
} catch (RuntimeException $exception) {
    $assert(true, 'Wrong middleware provider denied');
}
$assert($router->getRoutes()->getByName('fixture.pending')->getActionName() === UnavailableAction::class.'@__invoke', 'Pending controller was not replaced before resolution');
$assert(! class_exists('Foreign\\MissingController', false), 'Foreign controller loaded');
$assert($app->make('fixture.real.binding') instanceof stdClass, 'Real provider binding was skipped');
try {
    $router->get('unexpected', [RuntimeFixtureController::class, 'show']);
    throw new LogicException('Unexpected route accepted');
} catch (RuntimeException $exception) {
    $assert(true, 'Unknown route denied');
}
$console = new RuntimeConsoleApplication($app, $app['events'], 'fixture');
$console->setContainerCommandLoader();
$assert($console->has('fixture:allowed'), 'Declared command missing');
$assert(! $console->has('fixture:off-role'), 'Off-role command registered');
$assert(RuntimeOffRoleCommand::$constructed === 0, 'Off-role command constructor executed');
$console->resolve('Foreign\\MissingCommand');
$assert($console->find('fixture:pending') instanceof UnavailableCommand, 'Pending command resolved original class');
$assert(! class_exists('Foreign\\MissingCommand', false), 'Pending foreign command class loaded');
try {
    $console->resolve(RuntimeUnexpectedCommand::class);
    throw new LogicException('Unexpected command accepted');
} catch (RuntimeException $exception) {
    $assert(true, 'Unknown command denied');
}
try {
    $app->register(DatabaseServiceProvider::class);
    throw new LogicException('Unexpected provider accepted');
} catch (RuntimeException $exception) {
    $assert(true, 'Unknown provider denied');
}
try {
    (new PrincipalGuard(new UnavailablePrincipalResolver))->user();
    throw new LogicException('Unavailable Identity produced principal');
} catch (CapabilityUnavailable $exception) {
    $assert($exception->owner === 'identity', 'Wrong unavailable owner');
}
foreach (['queue', 'queue.worker', 'queue.listener', 'queue.connection', SyncQueue::class] as $abstract) {
    try {
        $app->make($abstract);
        throw new LogicException('Unsafe serialized queue engine resolved');
    } catch (CapabilityUnavailable $exception) {
        $assert($exception->reason === 'B1_JSON_dispatcher_pending', 'Wrong queue admission reason');
    }
}
$dispatcher = new Dispatcher($app, static fn () => $app->make('queue')->connection('sync'));
try {
    $dispatcher->dispatchSync(new RuntimeQueueSentinel);
    throw new LogicException('Sync dispatch entered payload engine');
} catch (CapabilityUnavailable $exception) {
    $assert(RuntimeQueueSentinel::$effects === 0, 'Sync serialize/handle/failure effects ran');
}
$app->singleton('view.engine.resolver', static fn () => new EngineResolver);
$views = $root.'/storage/hybrid/a2-tooling/view-sentinel-'.bin2hex(random_bytes(5));
mkdir($views, 0700, recursive: true);
$marker = $views.'/executed';
foreach (['plain.php', 'template.blade.php'] as $name) {
    file_put_contents($views.'/'.$name, '<?php file_put_contents('.var_export($marker, true).', "executed");');
}
$factory = new Factory($app->make('view.engine.resolver'), new FileViewFinder(new Filesystem, [$views]), $app['events']);
$creators = 0;
$factory->creator('*', static function () use (&$creators): void {
    $creators++;
});
$factory->composer('*', static function () use (&$creators): void {
    $creators++;
});
$responseFactory = new ResponseFactory($factory, new Redirector(new UrlGenerator($router->getRoutes(), Request::create('/'))));
$app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, $responseFactory);
foreach (['plain', 'template'] as $view) {
    try {
        response()->view($view);
        throw new LogicException('Template execution unexpectedly enabled');
    } catch (CapabilityUnavailable $exception) {
        $assert($exception->reason === 'compiled_view_seal_pending' && $creators === 0 && ! file_exists($marker), 'View creator/compiler/include effects executed');
        $handler = new Handler($app);
        $handler->shouldRenderJsonWhen(static fn () => true);
        $handler->renderable(static fn (CapabilityUnavailable $error) => response()->json($error->envelope(), 503));
        $response = $handler->render(Request::create('/page'), $exception);
        $assert($response->getStatusCode() === 503 && json_decode($response->getContent(), true)['error']['code'] === 'capability_unavailable', 'View denial did not produce JSON503');
    }
}
$trace = $app->compositionTrace->snapshot($app);
$assert(count($trace['registration_attempts']['providers']) >= 6, 'No actual provider invocation trace');
$assert($app->bound('db') === false, 'Fixture unexpectedly enabled database');
echo json_encode(['assertions' => $assertions, 'php' => PHP_VERSION, 'laravel' => Application::VERSION, 'scope' => 'framework_registration_fixture_not_owner_matrix'], JSON_THROW_ON_ERROR)."\n";
