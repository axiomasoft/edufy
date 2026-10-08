<?php

declare(strict_types=1);

$repository = dirname(__DIR__, 5);
$stage = $repository.'/storage/hybrid/small-profiles/probe-tree';
$runtime = $argv[1] ?? 'public';
$role = $argv[2] ?? 'http';
require $stage.'/vendor/autoload.php';
require $stage.'/bootstrap/runtime.php';

$kernelManifest = json_decode(file_get_contents($repository.'/architecture/manifests/kernel.json'), true, flags: JSON_THROW_ON_ERROR);
$contractManifest = json_decode(file_get_contents($repository.'/architecture/manifests/contracts.json'), true, flags: JSON_THROW_ON_ERROR);
$exactTechnical = array_fill_keys(array_column($kernelManifest['files'], 'class'), true);
foreach ($contractManifest['contracts'] as $entry) {
    if (in_array($runtime, $entry['consumers'], true)) {
        $exactTechnical[$entry['class']] = true;
    }
}
$foreignAttempts = [];
spl_autoload_register(static function (string $class) use (&$foreignAttempts, $exactTechnical): void {
    if (isset($exactTechnical[$class])) {
        return;
    }
    if (preg_match('/^(Identity|SchoolOrg|Platform|Government|Social|Notifications)\\\\/', $class)) {
        $foreignAttempts[] = $class;
        throw new LogicException('Foreign autoload attempted: '.$class);
    }
}, true, true);

$allFragments = [];
foreach (['framework', 'kernel', 'learning', 'public', 'admin'] as $name) {
    $allFragments[$name] = json_decode(file_get_contents($repository.'/architecture/composition/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
}
$records = [];
foreach (['framework', 'kernel', $runtime] as $name) {
    foreach ($allFragments[$name]['records'] as $record) {
        $records[$record['id']] = $record;
    }
}
$profile = json_decode(file_get_contents($repository.'/architecture/manifests/profiles.json'), true, flags: JSON_THROW_ON_ERROR);
$profilesById = array_column($profile['profiles'], null, 'id');
$ownerModules = $profilesById[$runtime]['modules'];
$providers = array_values(array_map(static fn (array $record): string => $record['target'], array_filter(
    $records,
    static fn (array $record): bool => $record['kind'] === 'provider',
)));
$activeRecords = array_keys(array_filter(
    $records,
    static fn (array $record): bool => in_array($role, $record['processes'], true)
        && in_array($record['disposition'], ['active', 'pending_capability'], true),
));
$selection = new App\Runtime\RuntimeSelection([
    'runtime' => $runtime,
    'process' => $role,
    'base_path' => $stage,
    'storage_root' => $stage.'/storage',
    'cache_root' => $stage.'/storage/never-created-cache',
    'context' => 'serve',
    'composition' => [
        'records' => $records,
        'capabilities' => $allFragments[$runtime]['capabilities'] ?? [],
        'profiles' => [$runtime => ['modules' => $ownerModules, 'processes' => [$role => ['providers' => $providers, 'records' => $activeRecords]]]],
    ],
    'artifact' => ['files' => json_decode(file_get_contents(__DIR__.'/probe-tree-receipt.json'), true, flags: JSON_THROW_ON_ERROR)['files']],
]);
$app = new App\Runtime\RuntimeApplication($stage, $selection);
$app->instance('config', new Illuminate\Config\Repository([
    'app' => ['env' => 'testing', 'debug' => true, 'key' => 'probe-key', 'providers' => []],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
    'view' => ['paths' => [], 'compiled' => $stage.'/storage/framework/views'],
    'database' => ['default' => 'forbidden', 'connections' => []],
]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->instance('events', new Illuminate\Events\Dispatcher($app));
$app->instance('router', $app->make(Illuminate\Routing\Router::class, ['events' => $app['events'], 'container' => $app]));

$frameworkProviders = [
    Illuminate\Auth\AuthServiceProvider::class,
    Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Database\DatabaseServiceProvider::class,
    Illuminate\Database\MigrationServiceProvider::class,
    Illuminate\Filesystem\FilesystemServiceProvider::class,
    Illuminate\View\ViewServiceProvider::class,
    Illuminate\Translation\TranslationServiceProvider::class,
    Illuminate\Hashing\HashServiceProvider::class,
];
$registeredProviderClasses = [];
foreach ($frameworkProviders as $provider) {
    $registeredProviderClasses[] = $provider;
    $app->register($provider);
}
$registeredProviderClasses[] = Edufy\Kernel\KernelServiceProvider::class;
$app->register(Edufy\Kernel\KernelServiceProvider::class);
$ownerProvider = match ($runtime) {
    'learning' => Tutoring\TutoringServiceProvider::class,
    'public' => Showcase\ShowcaseServiceProvider::class,
    'admin' => null,
};
if ($ownerProvider !== null) {
    $registeredProviderClasses[] = $ownerProvider;
    $app->register($ownerProvider);
}
$controllerAttempts = 0;
$app->beforeResolving(Showcase\Http\Controllers\PublicSiteController::class, static function () use (&$controllerAttempts): never { $controllerAttempts++; throw new LogicException('CONTROLLER_CONSTRUCTION_BOUNDARY'); });
$ownerBoot = true;
$lazyBootAttempts = 0;
foreach ([Showcase\Domain\Fsm\Policies\EnrollmentRequestPolicy::class, Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy::class, Showcase\Infrastructure\Erasure\ShowcaseErasureHandler::class, Showcase\Application\ShowcaseWriter::class, Showcase\Domain\Fsm\Guards\EnrollmentRequestGuard::class] as $lazyClass) {
    $app->beforeResolving($lazyClass, static function () use (&$ownerBoot, &$lazyBootAttempts): void { if ($ownerBoot) { $lazyBootAttempts++; throw new LogicException('LAZY_COLLABORATOR_BOOT_CONSTRUCTION'); } });
}
$app->boot();
$ownerBoot = false;

$effects = ['resolver' => 0, 'query' => 0, 'callback' => 0, 'dispatch' => 0];
$assertions = 0;
$check = static function (bool $ok, string $label) use (&$assertions): void {
    $assertions++;
    if (! $ok) {
        throw new RuntimeException('FAIL '.$label);
    }
};
$expectUnavailable = static function (App\Runtime\CapabilityUnavailable $error, string $operation) use ($allFragments, $check): void {
    $capability = $allFragments['public']['capabilities'][$operation];
    $expected = ['error' => [
        'code' => 'capability_unavailable',
        'operation' => $operation,
        'owner' => $capability['owner'],
        'reason' => $capability['reason'],
    ]];
    $check($error->envelope() === $expected, 'exact unavailable envelope '.$operation);
};
$check($registeredProviderClasses !== [], 'actual Laravel providers registered');
$check(($ownerProvider === null) === ($runtime === 'admin'), 'no synthetic Admin provider');
$check(! in_array('scheduler', $profilesById[$runtime]['process_roles'], true), $runtime.' scheduler forbidden');

if ($runtime === 'public') {
    $originalModelResolver = Illuminate\Database\Eloquent\Model::getConnectionResolver();
    Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($effects) implements Illuminate\Database\ConnectionResolverInterface {
        private array $counts;

        public function __construct(array &$counts) { $this->counts = &$counts; }

        public function connection($name = null)
        {
            $this->counts['query']++;
            throw new LogicException('DATABASE_BOUNDARY');
        }

        public function getDefaultConnection() { return 'forbidden'; }

        public function setDefaultConnection($name) { throw new LogicException('Database mutation forbidden'); }
    });
    if ($role === 'http') {
        $routes = $app['router']->getRoutes();
        $route = null;
        foreach ($routes as $registered) {
            if ($registered->getName() === 'showcase.public.site') {
                $route = $registered;
                break;
            }
        }
        $routeDescriptions = array_map(static fn ($registered): array => ['uri' => $registered->uri(), 'name' => $registered->getName(), 'action' => $registered->getActionName()], iterator_to_array($routes));
        $check($route !== null && str_contains($route->uri(), 'showcase') && str_contains($route->uri(), '{slug}'), 'actual Showcase route loaded '.json_encode($routeDescriptions));
        $check(in_array(Showcase\Http\Middleware\RequirePrivateSiteLookup::class, $route->gatherMiddleware(), true), 'actual route carries admission middleware');
        $response = null;
        try {
            $response = $app['router']->dispatch(Illuminate\Http\Request::create('/showcase/probe', 'GET'));
        } catch (App\Runtime\CapabilityUnavailable $error) {
            $expectUnavailable($error, 'public.showcase.private_site_lookup');
            $check($effects['resolver'] === 0 && $effects['query'] === 0, 'route admission before controller construction/query');
        }
        $check($response === null && $controllerAttempts === 0, 'public route stops before controller resolution');
    } else {
        $check(count($app['router']->getRoutes()) === 0, 'public owner route is HTTP only');
    }

    $fsm = $app->make(Platform\Infrastructure\StateMachine\StateMachineRegistry::class);
    $subject = $fsm->subject('enrollment_request');
    $edgeNames = array_map(static fn (object $edge): string => $edge->name, $subject['edges']);
    $check(array_values($edgeNames) === ['enrollment.take_in_review', 'enrollment.supplement_child_grade', 'enrollment.approve', 'enrollment.reject', 'enrollment.cancel'], 'original FSM edge topology retained');
    $creation = $fsm->creation('enrollment_request', 'enrollment.request');
    $check($creation->name === 'enrollment.request', 'request creation edge remains deferred metadata');
    $registeredCreation = $fsm->creation('enrollment_request', 'enrollment.register');
    $check($registeredCreation->name === 'enrollment.register', 'register creation edge remains deferred metadata');
    try {
        (reset($subject['edges'])->guard)([], []);
        $check(false, 'FSM execution should be pending');
    } catch (App\Runtime\CapabilityUnavailable $error) {
        $expectUnavailable($error, 'public.showcase.state_machine_execution');
    }
    $machineBuilders = [
        'make' => static fn () => $app->make(Showcase\Domain\Fsm\EnrollmentRequestMachine::class),
        'build' => static fn () => $app->build(Showcase\Domain\Fsm\EnrollmentRequestMachine::class),
        'new' => static fn () => new Showcase\Domain\Fsm\EnrollmentRequestMachine,
    ];
    foreach ($machineBuilders as $mode => $buildMachine) {
        $directEdge = $buildMachine()->transitions()[0];
        try {
            ($directEdge->guard)([], []);
            $check(false, 'FSM '.$mode.' execution should be pending');
        } catch (App\Runtime\CapabilityUnavailable $error) {
            $expectUnavailable($error, 'public.showcase.state_machine_execution');
        }
    }

    $lifecycle = $app->make(Edufy\Kernel\Lifecycle\LocalLifecycleRegistry::class)->snapshot();
    $check(($lifecycle['policies'][Showcase\Domain\Models\EnrollmentRequest::class] ?? null) === Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy::class
        && ($lifecycle['erasures']['pub_host']['handler'] ?? null) === Showcase\Infrastructure\Erasure\ShowcaseErasureHandler::class, 'actual lifecycle metadata registered');
    $retentionWitness = static function () use (&$effects): never {
        $effects['resolver']++;
        throw new LogicException('retention resolver ran before admission');
    };
    $retentionBuilders = [
        'make' => static fn () => $app->make(Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy::class),
        'build' => static fn () => $app->build(Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy::class),
        'new' => static fn () => new Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy,
        'injected' => static fn () => new Showcase\Infrastructure\Lifecycle\EnrollmentRequestRetentionPolicy($retentionWitness),
    ];
    $retention = $retentionBuilders['injected']();
    $check($retention->model() === Showcase\Domain\Models\EnrollmentRequest::class
        && $retention->mechanism() === 'tombstone'
        && $retention->settingKey() === 'privacy.soc_retention_days'
        && count($retention->guards()) === 4, 'pure retention metadata active');
    foreach ($retentionBuilders as $mode => $buildRetention) {
        try {
            $buildRetention()->purge(Carbon\CarbonImmutable::now());
            $check(false, 'retention '.$mode.' execution should be pending');
        } catch (App\Runtime\CapabilityUnavailable $error) {
            $expectUnavailable($error, 'public.showcase.retention_execution');
        }
    }
    $erasureWitness = static function () use (&$effects): never {
        $effects['resolver']++;
        throw new LogicException('erasure resolver ran before admission');
    };
    $erasureBuilders = [
        'make' => static fn () => $app->make(Showcase\Infrastructure\Erasure\ShowcaseErasureHandler::class),
        'build' => static fn () => $app->build(Showcase\Infrastructure\Erasure\ShowcaseErasureHandler::class),
        'new' => static fn () => new Showcase\Infrastructure\Erasure\ShowcaseErasureHandler,
        'injected' => static fn () => new Showcase\Infrastructure\Erasure\ShowcaseErasureHandler($erasureWitness),
    ];
    foreach ($erasureBuilders as $mode => $buildErasure) {
        try {
            $buildErasure()->erase('subject');
            $check(false, 'erasure '.$mode.' execution should be pending');
        } catch (App\Runtime\CapabilityUnavailable $error) {
            $expectUnavailable($error, 'public.showcase.erasure_execution');
        }
    }
    $registryWitness = static fn () => new class($effects) {
        private array $counts;

        public function __construct(array &$counts) { $this->counts = &$counts; }

        public function forEachContext(callable $operation): void
        {
            $this->counts['callback']++;
            $operation();
        }
    };
    try {
        (new Showcase\Infrastructure\Erasure\ShowcaseErasureHandler($registryWitness))->erase('subject');
        $check(false, 'erasure forEachContext should be pending');
    } catch (App\Runtime\CapabilityUnavailable $error) {
        $expectUnavailable($error, 'public.showcase.erasure_execution');
        $check($effects['callback'] === 0 && $effects['query'] === 0, 'erasure gate precedes forEachContext and model query');
    }
    $membershipWitness = static function () use (&$effects): never { $effects['resolver']++; throw new LogicException('membership resolver ran before admission'); };
    $parentWitness = static function () use (&$effects): never { $effects['resolver']++; throw new LogicException('parent resolver ran before admission'); };
    $policyBuilders = [
        'make' => static fn () => $app->make(Showcase\Domain\Fsm\Policies\EnrollmentRequestPolicy::class),
        'build' => static fn () => $app->build(Showcase\Domain\Fsm\Policies\EnrollmentRequestPolicy::class),
        'new' => static fn () => new Showcase\Domain\Fsm\Policies\EnrollmentRequestPolicy,
        'injected' => static fn () => new Showcase\Domain\Fsm\Policies\EnrollmentRequestPolicy($membershipWitness, $parentWitness),
    ];
    foreach ($policyBuilders as $mode => $buildPolicy) {
        try {
            $buildPolicy()->register('actor', ['site_id' => 'site']);
            $check(false, 'enrollment policy '.$mode.' should be pending');
        } catch (App\Runtime\CapabilityUnavailable $error) {
            $expectUnavailable($error, 'public.showcase.enrollment_authorization');
            $check($effects['resolver'] === 0 && $effects['query'] === 0, 'Identity/SchoolOrg policy admission before resolver/query');
        }
    }

    $connection = new Illuminate\Database\Connection(null);
    $app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));
    $beforeCallbacks = (new ReflectionProperty($connection, 'beforeExecutingCallbacks'))->getValue($connection);
    $check(count($beforeCallbacks) === 1, 'SQL guard attaches to supplied connection event');
    $check($app->make('db')->getConnections() === [], 'no DB connection created by boot or callback installation');
    $hints = $app['view']->getFinder()->getHints();
    $check(isset($hints['showcase']), 'Showcase view namespace registered as pending-render evidence');
    $migrations = $app->make('migrator')->paths();
    $check(($role === 'console') === in_array($stage.'/Modules/Showcase/database/migrations', $migrations, true), 'Showcase migrations console only');
    Illuminate\Database\Eloquent\Model::setConnectionResolver($originalModelResolver);
} elseif ($runtime === 'learning') {
    $check(count($app['router']->getRoutes()) === 0, 'Tutoring skeleton adds no routes');
    $check($app->make('migrator')->paths() === [], 'Tutoring skeleton adds no migrations');
} else {
    $check(count($app['router']->getRoutes()) === 0, 'Admin owns no routes in current source');
    $check($app->make('migrator')->paths() === [], 'Admin owns no migrations');
}

$check($lazyBootAttempts === 0, 'provider declarations do not construct lazy collaborators');
$check($effects === ['resolver' => 0, 'query' => 0, 'callback' => 0, 'dispatch' => 0], 'all effect witnesses remain zero');
$check($foreignAttempts === [], 'no foreign owner autoload attempts');
$loadedForeign = array_values(array_filter(get_included_files(), static fn (string $path): bool => preg_match('~/Modules/(Identity|SchoolOrg|Platform)/~', $path) === 1));
$check($loadedForeign === [], 'no foreign module files included');
$snapshot = $app->compositionTrace->snapshot($app);
$loadedOwnerProviders = array_values(array_filter($snapshot['loaded_providers'], static fn (string $provider): bool => str_starts_with($provider, 'Tutoring\\') || str_starts_with($provider, 'Showcase\\')));
$expectedOwnerProviders = $runtime === 'learning' ? [Tutoring\TutoringServiceProvider::class] : ($runtime === 'public' ? [Showcase\ShowcaseServiceProvider::class] : []);
$check($loadedOwnerProviders === $expectedOwnerProviders, 'actual owner provider invocation set');
if ($runtime === 'public') {
    $check(($snapshot['registries']['fsm']['status_write_bypasses'][0] ?? null) === ['class' => Showcase\Application\ShowcaseWriter::class, 'method' => 'finalizeActivation'], 'actual status write bypass declaration');
    $check(isset($snapshot['registries']['fsm']['creations']['enrollment_request']['enrollment.request'], $snapshot['registries']['fsm']['creations']['enrollment_request']['enrollment.register']), 'actual creation topology snapshot');
}
$receipt = [
    'status' => 'small_profile_role_probe_passed_source_gate_pending',
    'runtime' => $runtime,
    'process' => $role,
    'actual_owner_provider' => $ownerProvider,
    'registered_providers' => $registeredProviderClasses,
    'actual_routes' => array_map(static fn ($route): string => $route->uri(), iterator_to_array($app['router']->getRoutes())),
    'migrations' => $runtime === 'public' ? $app->make('migrator')->paths() : [],
    'effects' => $effects,
    'foreign_autoload_attempts' => $foreignAttempts,
    'foreign_included_files' => $loadedForeign,
    'trace' => $snapshot,
    'assertions' => $assertions,
    'php' => PHP_VERSION,
    'laravel' => $app->version(),
    'limitations' => [
        'all 15 owner source states remain pending until whole source gate',
        'view namespace is registered, but runtime view rendering remains compiled_view_seal_pending',
        'public site lookup, state machine execution, enrollment Identity/SchoolOrg authorization, retention and erasure execution remain named pending operations',
        'no full 15-tree/56-composition/112 cold-cached boot acceptance claimed',
    ],
];
$out = __DIR__.'/probe-'.$runtime.'-'.$role.'.json';
file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo json_encode(['status' => $receipt['status'], 'runtime' => $runtime, 'process' => $role, 'assertions' => $assertions]), "\n";
