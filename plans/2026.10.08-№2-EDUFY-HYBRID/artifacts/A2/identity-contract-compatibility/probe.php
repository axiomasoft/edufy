<?php

declare(strict_types=1);

// Bounded in-memory owner proof; this is not a final artifact/matrix bootstrap.
$repository = dirname(__DIR__, 5);
$stage = $repository.'/storage/hybrid/identity-contract-compatibility/probe-tree';
$role = $argv[1] ?? 'http';
$loader = require $stage.'/vendor/autoload.php';
if (!$loader->isClassMapAuthoritative()) { throw new LogicException('Expected fresh authoritative loader.'); }
require $stage.'/bootstrap/runtime.php';
$exportsInitiallyLoaded = [];
foreach (json_decode(file_get_contents($repository.'/architecture/manifests/contracts.json'), true, flags: JSON_THROW_ON_ERROR)['contracts'] as $entry) {
    if (in_array('identity', $entry['consumers'], true) && $entry['owner'] === 'school') {
        $class = $entry['class'];
        $exportsInitiallyLoaded[$class] = class_exists($class, false) || interface_exists($class, false);
        if ($exportsInitiallyLoaded[$class]) { throw new LogicException('Expected cold unloaded exported declaration: '.$class); }
        if (realpath($loader->findFile($class)) !== realpath($stage.'/'.$entry['source']['path'])) { throw new LogicException('Wrong cold export loader path: '.$class); }
    }
}
$effects = ['constructor' => 0, 'callback' => 0, 'serialize' => 0, 'unserialize' => 0, 'failed' => 0, 'db' => 0, 'network' => 0, 'dispatch' => 0];
$foreignAttempts = [];
spl_autoload_register(static function (string $class) use (&$foreignAttempts): void {
    if (str_starts_with($class, 'Platform\\') && str_contains($class, '\\Contracts\\') && $class !== 'Platform\\Contracts\\AccountRetentionClock') {
        return;
    }
    if (str_starts_with($class, 'Platform\\Infrastructure\\Tenancy\\') || str_starts_with($class, 'Platform\\Domain\\Models\\')) {
        return;
    }
    if (preg_match('/^(Contingent|SchoolOrg|Government|Messenger|Chatom|Files|Moderation)\\\\/', $class)
        || $class === 'Platform\\Contracts\\AccountRetentionClock' || $class === 'Platform\\PlatformServiceProvider') {
        $foreignAttempts[] = $class;
        throw new LogicException('Foreign autoload attempted: '.$class);
    }
}, true, true);
$records = [];
foreach (['framework', 'kernel', 'identity'] as $name) {
    foreach (json_decode(file_get_contents($repository.'/architecture/composition/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR)['records'] as $record) {
        $records[$record['id']] = $record;
    }
}
if (($argv[2] ?? null) === 'refresh-mutated-callback-hash') {
    $records['identity.settings.user']['callbacks']['authorize']['sha256'] = hash_file('sha256', $stage.'/Modules/Identity/src/IdentityServiceProvider.php');
}
$active = array_keys(array_filter($records, static fn (array $r): bool => in_array($role, $r['processes'], true) && in_array($r['disposition'], ['active', 'pending_capability'], true)));
$providers = array_values(array_map(static fn (array $r): string => $r['target'], array_filter($records, static fn (array $r): bool => $r['kind'] === 'provider')));
$capabilities = json_decode(file_get_contents($repository.'/architecture/composition/identity.json'), true, flags: JSON_THROW_ON_ERROR)['capabilities'];
$files = json_decode(file_get_contents(__DIR__.'/probe-tree-receipt.json'), true, flags: JSON_THROW_ON_ERROR)['files'];
$selection = new App\Runtime\RuntimeSelection(['runtime' => 'identity', 'process' => $role, 'base_path' => $stage,
    'storage_root' => $stage.'/storage', 'cache_root' => $stage.'/storage/never-created-cache', 'context' => 'serve',
    'composition' => ['records' => $records, 'capabilities' => $capabilities,
        'profiles' => ['identity' => ['modules' => ['Identity'], 'processes' => [$role => ['providers' => $providers, 'records' => $active]]]]],
    'artifact' => ['files' => $files]]);
$app = new App\Runtime\RuntimeApplication($stage, $selection);
$app->instance('config', new Illuminate\Config\Repository(['app' => ['env' => 'testing', 'debug' => true, 'key' => 'test-key', 'providers' => []],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
    'view' => ['paths' => [], 'compiled' => $stage.'/storage/framework/views'], 'database' => ['default' => 'forbidden', 'connections' => []]]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app['config']->set('az-guard', array_replace(require $stage.'/config/az-guard.php', require $stage.'/Modules/Identity/config/az-guard.php'));
$app['config']->set('auth', require $stage.'/Modules/Identity/config/auth.php');
foreach ([Illuminate\Auth\AuthServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Database\MigrationServiceProvider::class,
    Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\View\ViewServiceProvider::class,
    Illuminate\Translation\TranslationServiceProvider::class, Illuminate\Hashing\HashServiceProvider::class,
    Edufy\Kernel\KernelServiceProvider::class, Identity\IdentityServiceProvider::class,
    AzGuard\AzGuardServiceProvider::class, AzGuard\Context\AzGuardContextServiceProvider::class] as $provider) {
    $app->register($provider);
}
$app->boot();
// Resolving real migration metadata is safe: no repository/schema execution.
$migrations = $app->make('migrator')->paths();
Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($effects) implements Illuminate\Database\ConnectionResolverInterface {
    private array $counts;
    public function __construct(array &$counts) { $this->counts = &$counts; }
    public function connection($name = null) { $this->counts['db']++; throw new LogicException('DB effect forbidden.'); }
    public function getDefaultConnection() { return 'forbidden'; }
    public function setDefaultConnection($name) { throw new LogicException('DB mutation forbidden.'); }
});
$checks = 0;
$check = static function (bool $condition, string $name) use (&$checks): void {
    $checks++;
    if (! $condition) { throw new RuntimeException('FAIL: '.$name); }
};
$cases = [];
$unavailable = static function (string $id, callable $invoke, string $operation, string $owner, string $reason) use (&$cases, &$effects, &$foreignAttempts, $check): void {
    $before = $effects;
    try { $invoke(); } catch (App\Runtime\CapabilityUnavailable $error) {
        $expected = ['error' => ['code' => 'capability_unavailable', 'operation' => $operation, 'owner' => $owner, 'reason' => $reason]];
        $check($error->envelope() === $expected, $id.' exact envelope');
        $check($effects === $before && $foreignAttempts === [], $id.' zero effects/autoload');
        $cases[$id] = ['exception' => $error::class, 'envelope' => $error->envelope(), 'effects' => $effects, 'foreign_autoload_attempts' => count($foreignAttempts)];
        return;
    }
    $check(false, $id.' must be unavailable');
};
$check($app['config']->get('auth.providers.users.model') === Identity\Domain\Models\User::class, 'local Eloquent credentials');
$check(! in_array('Chatom\\Contracts\\Chatable', class_implements(Identity\Domain\Models\User::class), true), 'User has no Chatable declaration');
$user = (new Identity\Domain\Models\User)->forceFill(['id' => '10000000-0000-0000-0000-000000000001', 'password' => 'secret', 'remember_token' => 'token', 'is_platform_admin' => true]);
$check($user instanceof Illuminate\Contracts\Auth\Authenticatable && $user->getAuthPassword() === 'secret', 'local credential model retained');
$check($user->getHidden() === ['password', 'remember_token'], 'password/session credentials hidden');
$check(! method_exists($user, 'getChatomId') && ! method_exists($user, 'getChatomName') && ! method_exists($user, 'getChatomAvatar'), 'Chatom methods removed');
$check($user->getCasts()['is_platform_admin'] === 'boolean' && $user->getCasts()['merged_at'] === 'immutable_datetime', 'credential casts retained');
$check(array_keys($app->make(AzGuard\Contracts\AzGuardManagerInterface::class)->getPanels()) === ['admin', 'api'], 'actual owner panel registrations');
$check(Illuminate\Database\Eloquent\Relations\Relation::morphMap() === [], 'expected empty owner morph registry');
$check($app->make(Illuminate\Contracts\Auth\Access\Gate::class)->policies() === [], 'expected empty owner model policies');
$check($app->make(Edufy\Kernel\Lifecycle\LocalLifecycleRegistry::class)->snapshot()['erasures']['identity']['handler'] === Identity\Infrastructure\Erasure\IdentityErasureHandler::class, 'actual local lifecycle declaration');
$check(count($migrations) === ($role === 'console' ? 2 : 1), 'actual role migrations metadata');
foreach ([Identity\Contracts\AccountReader::class, Identity\Contracts\AccountRetentionClock::class, Identity\Contracts\ConsentHistory::class, Identity\Contracts\ConsentService::class, Identity\Contracts\ConsentWriteAuthorizer::class, Identity\Contracts\ParentRelationshipReader::class, Identity\Contracts\CanonicalAccountResolver::class, Identity\Contracts\StudentAgeReader::class, Identity\Contracts\BootstrapAdmin::class] as $abstract) {
    $check(str_starts_with($app->make($abstract)::class, 'Identity\\'), 'active local binding '.$abstract);
}
foreach (['schoolIds' => ['user'], 'inSchool' => ['user', 'school'], 'activeStaffUserIds' => [], 'adminDirectorStaffUserIds' => []] as $method => $args) {
    $unavailable('membership.'.$method, fn () => $app->make(Identity\Contracts\SchoolMembershipReader::class)->$method(...$args), 'identity.school_memberships', 'school', 'B2_C1_membership_protocol_pending');
}
foreach (['roleFor' => ['user', 'permission'], 'actorIdsFor' => ['permission']] as $method => $args) {
    $unavailable('permission.'.$method, fn () => $app->make(Identity\Contracts\SchoolPermissionReader::class)->$method(...$args), 'identity.school_permissions', 'school', 'B2_C1_permission_protocol_pending');
}
foreach (['Identity\\Contracts\\SchoolContextResolver' => 'identity.school_context', 'Identity\\Application\\Authorization\\ExplicitSchoolContextResolver' => 'identity.school_context',
    'Identity\\Contracts\\SchoolOnboardingService' => 'identity.school_onboarding', 'Identity\\Application\\Onboarding\\SettingsSchoolOnboardingService' => 'identity.school_onboarding',
    'Identity\\Contracts\\PrivacyReviewAuthority' => 'identity.privacy_review', 'Identity\\Application\\Consents\\PrivacyReviewAuthorizer' => 'identity.privacy_review',
    'Identity\\Contracts\\SchoolCreationAuthorizer' => 'identity.school_creation', 'Identity\\Application\\Bootstrap\\AuthorizeSchoolCreation' => 'identity.school_creation',
    'Identity\\Application\\Users\\MergeDuplicateAccounts' => 'identity.account_merge', 'Identity\\Application\\Authorization\\AuditedContingentRead' => 'identity.audited_school_read'] as $abstract => $operation) {
    $unavailable('make.'.$abstract, fn () => $app->make($abstract), $operation, 'identity', 'B2_owner_protocol_pending');
}
$app->alias(Identity\Contracts\SchoolContextResolver::class, 'identity.probe.school-context');
$unavailable('make.alias', fn () => $app->make('identity.probe.school-context'), 'identity.school_context', 'identity', 'B2_owner_protocol_pending');
$app->bind('identity.probe.nested', fn ($container) => $container->make(Identity\Contracts\SchoolContextResolver::class));
$unavailable('make.nested', fn () => $app->make('identity.probe.nested'), 'identity.school_context', 'identity', 'B2_owner_protocol_pending');
$factory = $app->getBindings()[Identity\Contracts\SchoolContextResolver::class]['concrete'];
$unavailable('container.registered-factory', fn () => $factory($app), 'identity.school_context', 'identity', 'B2_owner_protocol_pending');
$scope = $app->make(Edufy\Kernel\Settings\LocalSettingsScopeRegistry::class)->checkFor('user');
$check($scope(null, null, false) === false, 'settings missing id denial');
$check($scope('user', null, false) === false, 'settings missing school denial before DB');
$unavailable('callback.settings.school', fn () => $scope('user', 'school', false), 'identity.school_memberships', 'school', 'B2_C1_membership_protocol_pending');
$tenant = $app->make(Platform\Contracts\TenantContext::class);
$layer = $app->make(AzGuard\Contracts\PermissionLayer::class);
$check($layer instanceof Identity\Infrastructure\Authorization\IdentityPermissionLayer, 'context package cannot override owner layer');
$tenant->runPlatform(fn () => $unavailable('permission.admin', fn () => $layer->apply(AzGuard\Registry\Values\PermissionSet::empty(), $user, 'admin'), 'identity.school_memberships', 'school', 'B2_C1_membership_protocol_pending'));
$check($layer->apply(AzGuard\Registry\Values\PermissionSet::empty(), $user, 'app')->keys() === [], 'Identity has no school grant logic');
$catalog = $app->make(AzGuard\Registry\Contracts\PermissionCatalog::class);
$check(count($catalog->all('admin')) === 2 && count($catalog->all('api')) === 16, 'local account/API permission catalog retained');
$check(isset($app->make(Illuminate\Contracts\Auth\Access\Gate::class)->abilities()['direct-grant']), 'actual package direct grant ability');
$app->bind(Platform\Contracts\AuditPort::class, function () use (&$effects): never { $effects['constructor']++; throw new LogicException('Audit construction forbidden for local reads.'); });
$app->forgetInstance(Identity\Contracts\ConsentService::class);
$app->forgetInstance(Identity\Application\Consents\AppendOnlyConsentService::class);
$check($app->make(Identity\Contracts\ConsentService::class) instanceof Identity\Application\Consents\AppendOnlyConsentService, 'local consent resolution remains lazy with forbidden audit binding');
$request = new Identity\Contracts\ConsentRequest('actor', 'subject', 'test', Identity\Contracts\ConsentScope::Platform, null, 'v1');
foreach (['grant','revoke'] as $method) {
    $unavailable('consent.'.$method, fn () => $app->make(Identity\Contracts\ConsentService::class)->$method($request), 'identity.consent_audit', 'platform', 'B1_B4_owner_audit_protocol_pending');
}
$direct = new Identity\Application\Authorization\ExplicitSchoolContextResolver($app->make(Identity\Contracts\SchoolMembershipReader::class), $tenant,
    $app->make(AzGuard\Context\AuthorizationContextManager::class), $app->make(AzGuard\Contracts\PermissionResolverInterface::class));
foreach (['availableSchools' => ['user'], 'resolve' => ['user','school'], 'runForSchool' => ['user','school',function () use (&$effects): never { $effects['callback']++; throw new LogicException('Protected callback executed.'); }]] as $method => $args) {
    $unavailable('direct.school-context.'.$method, fn () => $direct->$method(...$args), 'identity.school_context', 'identity', 'B2_owner_protocol_pending');
}
$console = new App\Runtime\RuntimeConsoleApplication($app, $app['events'], $app->version());
$commandRecords = array_filter($records, static fn (array $r): bool => $r['kind'] === 'command' && str_starts_with($r['id'], 'identity.'));
foreach ($commandRecords as $record) {
    $check($console->has($record['target']) === ($role === 'console'), 'actual command role admission '.$record['target']);
    if ($role === 'console' && $record['disposition'] === 'pending_capability') {
        $check(! class_exists($record['class'], false), 'pending original command class never autoloaded '.$record['target']);
        $command = $console->find($record['target']);
        $input = [];
        foreach ($command->getDefinition()->getArguments() as $argument) {
            if ($argument->isRequired()) { $input[$argument->getName()] = $argument->isArray() ? ['blocked'] : 'blocked'; }
        }
        $cap = $capabilities[$record['capability']];
        $unavailable('command.'.$record['target'], fn () => $command->run(new Symfony\Component\Console\Input\ArrayInput($input), new Symfony\Component\Console\Output\BufferedOutput), $record['capability'], $cap['owner'], $cap['reason']);
    }
}
if ($role === 'console') {
    $output = new Symfony\Component\Console\Output\BufferedOutput;
    $code = $console->find('guard:catalog')->run(new Symfony\Component\Console\Input\ArrayInput(['--format' => 'json']), $output);
    $check($code === 0 && str_contains($output->fetch(), 'admin.account.merge'), 'actual active local catalog command');
}
// Independent Major repair: build() bypasses bindings and beforeResolving callbacks.
// Port constructors are witnesses that throw; they never fabricate business data.
$constructorWitnesses = [];
foreach ([Platform\Contracts\AuditPort::class, Platform\Contracts\SettingsPort::class,
    Identity\Contracts\PlatformModerationReader::class, Identity\Contracts\SchoolPermissionReader::class,
    Identity\Contracts\SchoolMembershipReader::class, AzGuard\Contracts\PermissionResolverInterface::class] as $port) {
    $app->forgetInstance($port);
    $app->bind($port, function () use ($port, &$effects, &$constructorWitnesses): never {
        $effects['constructor']++;
        $constructorWitnesses[] = $port;
        throw new LogicException('Port resolved before admission: '.$port);
    });
}
$protectedRead = function () use (&$effects): never { $effects['callback']++; throw new LogicException('Read callback executed before admission.'); };
$surfaces = [
    Identity\Application\Authorization\ExplicitSchoolContextResolver::class => ['identity.school_context', ['availableSchools' => ['user'], 'resolve' => ['user','school'], 'runForSchool' => ['user','school',$protectedRead]]],
    Identity\Application\Onboarding\SettingsSchoolOnboardingService::class => ['identity.school_onboarding', ['choosePath' => ['school',Identity\Contracts\OnboardingChannel::ParentSelfService], 'linkParent' => ['school','parent','student']]],
    Identity\Application\Consents\PrivacyReviewAuthorizer::class => ['identity.privacy_review', ['authorize' => ['actor',false]]],
    Identity\Application\Bootstrap\AuthorizeSchoolCreation::class => ['identity.school_creation', ['assertAllowed' => ['actor','country']]],
    Identity\Application\Users\MergeDuplicateAccounts::class => ['identity.account_merge', ['merge' => ['actor','source','target','source:target','evidence']]],
    Identity\Application\Authorization\AuditedContingentRead::class => ['identity.audited_school_read', ['execute' => ['actor','permission','object','id',$protectedRead]]],
    Identity\Application\Consents\AppendOnlyConsentService::class => ['identity.consent_audit', ['grant' => [$request], 'revoke' => [$request]]],
];
$constructorCases = [];
foreach ($surfaces as $class => [$operation,$methods]) {
    foreach (['build','new'] as $mode) {
        $before = $effects;
        $object = $mode === 'build' ? $app->build($class) : new $class;
        $check($effects === $before && $constructorWitnesses === [], $mode.' constructor pure '.$class);
        $constructorCases[$mode.'.'.$class] = ['class' => $object::class, 'effects' => $effects, 'port_constructor_witnesses' => $constructorWitnesses];
        foreach ($methods as $method => $args) {
            $cap = $capabilities[$operation];
            $unavailable($mode.'.'.$class.'::'.$method, fn () => $object->$method(...$args), $operation, $cap['owner'], $cap['reason']);
            $parameters = [];
            foreach ((new ReflectionMethod($class, $method))->getParameters() as $index => $parameter) { $parameters[$parameter->getName()] = $args[$index]; }
            $unavailable('call.'.$mode.'.'.$class.'::'.$method, fn () => $app->call([$object,$method], $parameters), $operation, $cap['owner'], $cap['reason']);
        }
    }
    // Named and original positional constructor injection remain accepted, without executing lazy factories.
    $constructor = new ReflectionMethod($class, '__construct');
    $injected = [];
    foreach ($constructor->getParameters() as $parameter) {
        $injected[$parameter->getName()] = function () use (&$effects): never { $effects['constructor']++; throw new LogicException('Injected lazy port executed before admission.'); };
    }
    $before = $effects;
    $named = new $class(...$injected);
    $positional = new $class(...array_values($injected));
    $check($effects === $before, 'named/positional constructor captures lazily '.$class);
    foreach (['named' => $named, 'positional' => $positional] as $mode => $object) {
        foreach ($methods as $method => $args) {
            $cap = $capabilities[$operation];
            $unavailable('new.'.$mode.'.'.$class.'::'.$method, fn () => $object->$method(...$args), $operation, $cap['owner'], $cap['reason']);
        }
    }
}
$unavailable('container.call.class-at-method', fn () => $app->call(Identity\Application\Authorization\AuditedContingentRead::class.'@execute', ['actorId' => 'actor','permission' => 'permission','objectType' => 'object','objectId' => 'id','read' => $protectedRead]), 'identity.audited_school_read', 'identity', 'B2_owner_protocol_pending');
// Local consent reads are exercised only up to a separately counted, fail-fast DB boundary.
// No SQL executes and these intentional local read attempts are not hidden in zero-effect admission cases.
$mainResolver = Illuminate\Database\Eloquent\Model::getConnectionResolver();
$localReadEffects = ['db_boundary' => 0];
Illuminate\Database\Eloquent\Model::setConnectionResolver(new class($localReadEffects) implements Illuminate\Database\ConnectionResolverInterface {
    private array $counts;
    public function __construct(array &$counts) { $this->counts = &$counts; }
    public function connection($name = null) { $this->counts['db_boundary']++; throw new LogicException('Expected local consent read DB boundary.'); }
    public function getDefaultConnection() { return 'forbidden'; }
    public function setDefaultConnection($name) { throw new LogicException('DB mutation forbidden.'); }
});
$localReadCases = [];
foreach (['build','new'] as $mode) {
    $object = $mode === 'build' ? $app->build(Identity\Application\Consents\AppendOnlyConsentService::class) : new Identity\Application\Consents\AppendOnlyConsentService;
    foreach (['current' => ['subject','type',Identity\Contracts\ConsentScope::Platform,null], 'currentScoped' => ['subject','type','class','class-id'], 'isGranted' => ['subject','type',null]] as $method => $args) {
        $before = $effects;
        $previous = $localReadEffects['db_boundary'];
        try { $tenant->runPlatform(fn () => $object->$method(...$args)); $check(false, 'local read must reach DB boundary'); }
        catch (LogicException $error) {
            $check($error->getMessage() === 'Expected local consent read DB boundary.', 'local consent read remains active '.$mode.'::'.$method);
            $check($effects === $before && $constructorWitnesses === [] && $localReadEffects['db_boundary'] === $previous+1, 'local read never resolves audit '.$mode.'::'.$method);
            $localReadCases[$mode.'::'.$method] = ['local_db_boundary_reached' => true, 'port_constructor_witnesses' => $constructorWitnesses, 'admission_effects' => $effects];
        }
    }
}
Illuminate\Database\Eloquent\Model::setConnectionResolver($mainResolver);
$check($constructorWitnesses === [], 'all build/new methods avoid bound remote ports before admission');
$trace = $app->compositionTrace->snapshot($app);
$check($trace['routes'] === [] && $trace['schedules'] === [], 'expected empty owner HTTP/schedules');
$check($effects === array_fill_keys(array_keys($effects), 0) && $foreignAttempts === [], 'all observed effect counters zero');
foreach (['Modules/SchoolOrg', 'Modules/Contingent', 'Modules/Government', 'Modules/Files', 'Modules/Platform', 'vendor/axioma-studio/chatom'] as $path) { $check(! file_exists($stage.'/'.$path), 'physical absence '.$path); }
foreach (['SchoolOrg\\SchoolOrgServiceProvider','Contingent\\ContingentServiceProvider','Government\\GovernmentServiceProvider','Platform\\PlatformServiceProvider','Platform\\Contracts\\AccountRetentionClock','Chatom\\Contracts\\Chatable'] as $class) { $check(! class_exists($class, false) && $loader->findFile($class) === false, 'foreign class/loader absence '.$class); }
$result = ['status' => 'bounded_owner_probe_passed_source_acceptance_pending', 'process' => $role, 'checks' => $checks,
    'toolchain' => ['php' => PHP_VERSION, 'laravel' => $app->version(), 'image' => 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'],
    'catalog_builders' => array_map(static fn (object $builder): string => $builder::class, iterator_to_array($app->tagged(AzGuard\AzGuardManager::CATALOG_BUILDERS_TAG))),
    'constructor_cases' => $constructorCases, 'local_consent_read_cases' => $localReadCases, 'local_read_effects' => $localReadEffects,
    'cases' => $cases, 'effects' => $effects, 'foreign_autoload_attempts' => $foreignAttempts, 'trace' => $trace];
file_put_contents(__DIR__.'/probe-'.$role.'.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
echo json_encode(['status' => $result['status'], 'process' => $role, 'checks' => $checks, 'cases' => count($cases), 'effects' => $effects])."\n";

$compatibilityExports = [];
foreach (json_decode(file_get_contents($repository.'/architecture/manifests/contracts.json'), true, flags: JSON_THROW_ON_ERROR)['contracts'] as $entry) {
    if (in_array('identity', $entry['consumers'], true) && $entry['owner'] === 'school') {
        $class = $entry['class'];
        if (realpath($loader->findFile($class)) !== realpath($stage.'/'.$entry['source']['path'])) { throw new LogicException('Wrong export loader path: '.$class); }
        $reflection = new ReflectionClass($class);
        if (realpath($reflection->getFileName()) !== realpath($stage.'/'.$entry['source']['path'])) { throw new LogicException('Wrong declaration path: '.$class); }
        $compatibilityExports[$class] = ['source' => $entry['source'], 'actual_file' => $reflection->getFileName(), 'wire_ready' => $entry['wire_ready'], 'initially_loaded' => $exportsInitiallyLoaded[$class]];
    }
}
file_put_contents(__DIR__.'/exports-'.$role.'.json', json_encode($compatibilityExports, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
