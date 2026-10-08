<?php

declare(strict_types=1);

// Explicit receipt fixtures and in-memory noDB applications. No .env/bootstrap.
$repository = dirname(__DIR__, 5);
$runtime = $argv[3] ?? 'files';
$root = $repository.'/storage/hybrid/registry-provenance-review/'.$runtime;
$role = $argv[1] ?? 'console';
$out = $root.'/storage';
require $root.'/vendor/autoload.php';
require $root.'/bootstrap/runtime.php';
$checks = [];
$check = static function (bool $condition, string $name) use (&$checks): void {
    if (! $condition) { throw new LogicException('FAILED: '.$name); }
    $checks[$name] = 'PASS';
};
$deny = static function (callable $body, string $name, ?string $reason = null) use ($check): void {
    try { $body(); } catch (Throwable $error) {
        $check($reason === null || str_contains($error->getMessage(), $reason), $name.' ['.$error->getMessage().']');
        return;
    }
    throw new LogicException('Unexpected admission: '.$name);
};
$map = require $root.'/vendor/composer/autoload_classmap.php';
$check(isset($map['App\\Runtime\\RuntimeApplication'], $map['Edufy\\Kernel\\KernelServiceProvider']), 'fresh Composer contains runtime and Kernel');
$inventory = json_decode(file_get_contents($root.'/fixture-receipt.json'), true, flags: JSON_THROW_ON_ERROR)['files'];
$composition = json_decode(file_get_contents($root.'/runtime/composition.json'), true, flags: JSON_THROW_ON_ERROR);
foreach (['packages/kernel/src/KernelServiceProvider.php', 'packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php',
    'packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php', 'app/Runtime/CompositionTrace.php'] as $currentSource) {
    $check(hash_file('sha256', $repository.'/'.$currentSource) === ($inventory[$currentSource] ?? null), 'current production bytes '.$currentSource);
}
$effects = ['db' => 0, 'foreign_loader' => 0, 'factory' => 0, 'exemption_methods' => 0];
$makeApp = static function (string $runtime = 'files', ?array $alter = null) use ($root, $out, $role, $composition, $inventory, &$effects): App\Runtime\RuntimeApplication {
    $receipt = ['base_path' => $root, 'storage_root' => $out, 'cache_root' => $root.'/storage/never-created-cache', 'runtime' => $runtime, 'process' => $role,
        'context' => 'build', 'revision' => 'registry-current-source-fixture', 'composition_sha256' => hash('sha256', json_encode($composition)),
        'artifact_sha256' => hash('sha256', json_encode($inventory)), 'artifact' => ['files' => $inventory], 'composition' => $composition];
    if ($alter !== null) { $receipt = array_replace_recursive($receipt, $alter); }
    $app = new App\Runtime\RuntimeApplication($root, new App\Runtime\RuntimeSelection($receipt));
    foreach (['db.connection', Illuminate\Database\Connection::class] as $key) {
        $app->beforeResolving($key, static function () use (&$effects): never { $effects['db']++; throw new LogicException('DB forbidden'); });
    }
    $app->instance('config', new Illuminate\Config\Repository(['app' => ['env' => 'testing', 'debug' => true, 'key' => 'fixture-key', 'providers' => []],
        'database' => ['default' => 'forbidden', 'connections' => []], 'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        'view' => ['paths' => [], 'compiled' => $root.'/storage/framework/views']]));
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    $app->register(Edufy\Kernel\KernelServiceProvider::class);
    return $app;
};
if ($runtime === 'school') {
    $app = $makeApp('school');
    $app['config']->set('az-guard', array_replace(require $root.'/config/az-guard.php', require $root.'/Modules/SchoolOrg/config/az-guard.php'));
    $app['config']->set('auth', ['defaults' => ['guard' => 'web'], 'guards' => ['web' => ['driver' => 'principal']], 'providers' => []]);
    foreach ([Illuminate\Auth\AuthServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class,
        Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Database\MigrationServiceProvider::class,
        Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\View\ViewServiceProvider::class,
        Illuminate\Translation\TranslationServiceProvider::class, Illuminate\Hashing\HashServiceProvider::class,
        SchoolOrg\SchoolOrgServiceProvider::class, Contingent\ContingentServiceProvider::class, Timetable\TimetableServiceProvider::class,
        Journal\JournalServiceProvider::class, Analytics\AnalyticsServiceProvider::class,
        AzGuard\AzGuardServiceProvider::class, AzGuard\Context\AzGuardContextServiceProvider::class] as $provider) { $app->register($provider); }
    $app->bind('db', static function ($app) use (&$effects) {
        return new class($app, $app->make('db.factory'), $effects) extends Illuminate\Database\DatabaseManager {
            private array $effects;
            public function __construct($app, $factory, array &$effects) { parent::__construct($app, $factory); $this->effects = &$effects; }
            public function connection($name = null) { $this->effects['db']++; throw new LogicException('DB forbidden before connection'); }
        };
    });
    $app->boot();
    $check($effects['db'] === 0 && $app->make('db')->getConnections() === [], 'actual five School owner providers boot with zero SQL/connections');
    $trace = $app->compositionTrace->snapshot($app);
    $entry = $trace['registry_evidence']['tenant_sql_owner_exemptions']['entries'][0];
    $check($entry['class'] === Contingent\Infrastructure\Tenancy\ContingentTenantSqlExemption::class
        && $entry['provider'] === Contingent\ContingentServiceProvider::class && $entry['process'] === $role
        && $entry['record'] === null && $entry['disposition'] === null && $entry['capability'] === null, 'actual full School boot SQL provenance retains Contingent null record');
    $check($trace['registries']['tenant_sql_owner_exemptions'] === [Contingent\Infrastructure\Tenancy\ContingentTenantSqlExemption::class]
        && $app->registrationScope->current() === null && $effects['db'] === 0, 'actual public School trace after scope unwind without SQL');
    echo json_encode(['status' => 'PASS', 'role' => $role, 'runtime' => 'school', 'assertions' => count($checks), 'checks' => $checks, 'effects' => $effects, 'php' => PHP_VERSION, 'runtime_matrix' => 'not_run', 'source_status' => 'pending'], JSON_PRETTY_PRINT)."\n";
    exit;
}
$readerClass = Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class;
$check(! class_exists($readerClass, false), 'real Files reader initially unloaded for '.$role);
$app = $makeApp();
$trace = $app->compositionTrace->snapshot($app);
$check($trace['registries']['tenant_sql_owner_exemptions'] === null
    && $trace['registry_evidence']['tenant_sql_owner_exemptions'] === ['resolved' => false, 'entries' => []], 'public unresolved SQL trace');
$sql = $app->make(Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry::class);
$trace = $app->compositionTrace->snapshot($app);
$check($trace['registries']['tenant_sql_owner_exemptions'] === []
    && $trace['registry_evidence']['tenant_sql_owner_exemptions'] === ['resolved' => true, 'entries' => []], 'public resolved empty SQL trace');
$foreignNames = [];
$foreignLoader = static function (string $class) use (&$effects, &$foreignNames): void { if (str_contains($class, '\\')) { $effects['foreign_loader']++; $foreignNames[] = $class; } };
spl_autoload_register($foreignLoader);
$stack = spl_autoload_functions();
$app->register(Files\FilesServiceProvider::class);
$app->boot();
$check(spl_autoload_functions() === $stack, 'real boot restores ordered loader callbacks');
$check($app->registrationScope->current() === null, 'real Files scope unwound');
$retention = $app->make(Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry::class);
$snapshot = $retention->snapshot();
$entry = $snapshot['files.retention.attachment-holds'];
$check($entry['class'] === $readerClass && $entry['factory']['provider'] === Files\FilesServiceProvider::class
    && $entry['factory']['record'] === 'files.retention.reader.attachment-holds' && $entry['execution_resolved'] === false,
    'real fragment reader admitted without class field');
$check($retention->snapshot() === $snapshot, 'retention snapshot is immutable and lazy');
$resolved = $retention->resolve('files.retention.attachment-holds');
$check($resolved::class === $readerClass && $app->registrationScope->current() === null, 'retention resolve revalidates after boot unwind');
$check($retention->snapshot() === $snapshot && spl_autoload_functions() === $stack, 'resolve preserves descriptor and exact loaders');
$deny(fn () => $resolved->hasLegalHold('Identity\\User', '00000000-0000-4000-8000-000000000001'),
    'actual owner capability remains unavailable', 'files.attachments.owner-contract');
$trace = $app->compositionTrace->snapshot($app);
$proof = $trace['registry_evidence']['tenant_sql_owner_exemptions'];
$check($trace['registries']['tenant_sql_owner_exemptions'] === [Files\Infrastructure\Tenancy\FilesTenantSqlExemption::class]
    && $proof['resolved'] === true && count($proof['entries']) === 1, 'public exact SQL committed set');
$sqlEntry = $proof['entries'][0];
$check($sqlEntry['provider'] === Files\FilesServiceProvider::class && $sqlEntry['owner'] === 'Files'
    && $sqlEntry['process'] === $role && $sqlEntry['record'] === 'files.tenant.sql-exemption'
    && $sqlEntry['registration_source']['sha256'] === $inventory['Modules/Files/src/FilesServiceProvider.php'], 'actual Files SQL provider/process/source/record');
$check(array_keys($sqlEntry) === ['class', 'owner', 'provider', 'process', 'path', 'sha256', 'source_scope', 'registration_source', 'record', 'disposition', 'capability'], 'public SQL evidence exact shape');
foreach ([null, Files\FilesServiceProvider::class, Contingent\ContingentServiceProvider::class] as $scope) {
    $body = fn () => $sql->register(new Files\Infrastructure\Tenancy\FilesTenantSqlExemption);
    $deny($scope === null ? $body : fn () => $app->registrationScope->run($scope, $body), 'duplicate SQL scope '.($scope ?? 'null'), 'unique');
    $check($app->compositionTrace->snapshot($app)['registry_evidence']['tenant_sql_owner_exemptions'] === $proof, 'duplicate preserves commit '.($scope ?? 'null'));
}
$deny(fn () => $retention->register('files.retention.attachment-holds', $readerClass, static fn () => null), 'duplicate retention before callbacks', 'unique');
$deny(fn () => $retention->register('new', 'Foreign\\Unloaded', static fn () => null), 'no provider before autoload', 'registry-provider');
$check($effects['foreign_loader'] === 0 && $effects['db'] === 0, 'real admission and trace execute no foreign loader/DB '.json_encode($foreignNames));
spl_autoload_unregister($foreignLoader);

// Direct lifecycle checks use inert callback hooks and actual side-effect-free objects.
$allows = static fn (string $class): bool => true;
$exemption = new Files\Infrastructure\Tenancy\FilesTenantSqlExemption;
$otherExemption = new class implements Platform\Contracts\TenantSqlOwnerExemption {
    public function bypassesStatement(string $sql): bool { throw new LogicException('Exemption method forbidden'); }
    public function bypassesPlatformRead(string $sql, array $frames): bool { throw new LogicException('Exemption method forbidden'); }
    public function bypassesSelect(string $table, array $frames): bool { throw new LogicException('Exemption method forbidden'); }
    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Illuminate\Database\Connection $connection): bool { throw new LogicException('Exemption method forbidden'); }
};
$deny(fn () => new Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry($allows, static fn (): array => [], null), 'half configured SQL hooks', 'together');
foreach (['false-guard', 'throw-guard', 'throw-admission', 'throw-publication'] as $failure) {
    $calls = ['guard' => 0, 'admission' => 0, 'publication' => 0];
    $registry = new Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry(
        static function () use (&$calls, $failure): bool { $calls['guard']++; if ($failure === 'throw-guard') { throw new LogicException($failure); } return $failure !== 'false-guard'; },
        static function () use (&$calls, $failure): array { $calls['admission']++; if ($failure === 'throw-admission') { throw new LogicException($failure); } return []; },
        static function () use (&$calls, $failure): void { $calls['publication']++; throw new LogicException($failure); });
    $deny(fn () => $registry->register($exemption), 'SQL '.$failure);
    $check($registry->snapshot() === [], 'SQL rollback '.$failure);
    $check($calls['guard'] === 1 && $calls['admission'] === (in_array($failure, ['throw-admission', 'throw-publication'], true) ? 1 : 0)
        && $calls['publication'] === ($failure === 'throw-publication' ? 1 : 0), 'SQL callback ordering '.$failure);
}
$counts = ['guard' => 0, 'admission' => 0, 'publication' => 0];
$successful = new Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry(
    static function () use (&$counts): bool { $counts['guard']++; return true; },
    static function () use (&$counts): array { $counts['admission']++; return ['class' => Files\Infrastructure\Tenancy\FilesTenantSqlExemption::class]; },
    static function () use (&$counts): void { $counts['publication']++; });
$successful->register($exemption);
$check($counts === ['guard' => 1, 'admission' => 1, 'publication' => 1], 'SQL successful registration callbacks each once');
for ($attempt = 0; $attempt < 3; $attempt++) {
    $deny(fn () => $successful->register($exemption), 'SQL duplicate before any hook '.$attempt, 'unique');
    $check($counts === ['guard' => 1, 'admission' => 1, 'publication' => 1], 'SQL duplicate zero callback effects '.$attempt);
}
foreach (['guard', 'admission', 'publication'] as $phase) {
    $registry = null;
    $nested = static function () use (&$registry, $otherExemption): never { $registry->register($otherExemption); throw new LogicException('nested unexpectedly passed'); };
    $registry = new Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry(
        static function () use ($nested, $phase): bool { if ($phase === 'guard') { $nested(); } return true; },
        static function () use ($nested, $phase): array { if ($phase === 'admission') { $nested(); } return []; },
        static function () use ($nested, $phase): void { if ($phase === 'publication') { $nested(); } });
    $deny(fn () => $registry->register($exemption), 'SQL reentry '.$phase, 'reentry');
    $check($registry->snapshot() === [], 'SQL reentry rollback '.$phase);
}
$legacy = $makeApp();
$legacySql = new Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry($allows);
$legacySql->register($exemption);
$legacy->instance(Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry::class, $legacySql);
$deny(fn () => $legacy->compositionTrace->snapshot($legacy), 'legacy populated registry cannot invent evidence', 'committed evidence');
$foreignApp = $makeApp();
$foreignApp->instance(Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry::class, $sql);
$deny(fn () => $foreignApp->compositionTrace->snapshot($foreignApp), 'distinct applications cannot borrow SQL commits', 'committed evidence');

// Inert inline source fixtures are included in the fresh Composer projection.
// They exercise the real private admission path and reference capture revalidation.
$fixtureReceipt = $app->selection->receipt;
$fixturePath = 'Modules/Files/src/RegistryCaptureProvider.php';
$fixtureSource = ['path' => $fixturePath, 'sha256' => $inventory[$fixturePath]];
$fixtureProvider = Files\RegistryCaptureProvider::class;
$fixtureReceipt['composition']['profiles']['files']['processes'][$role]['providers'][] = $fixtureProvider;
$fixtureRecords = ['fixture.provider' => ['id' => 'fixture.provider', 'kind' => 'provider', 'target' => $fixtureProvider,
    'provider' => $fixtureProvider, 'source' => $fixtureSource, 'processes' => [$role], 'disposition' => 'active', 'capability' => null]];
foreach (['scalar', 'nested', 'capture'] as $suffix) {
    $id = 'fixture.'.$suffix;
    $fixtureRecords[$id] = ['id' => $id, 'kind' => 'lifecycle', 'target' => $id, 'provider' => $fixtureProvider,
        'source' => $fixtureSource, 'processes' => [$role], 'disposition' => 'active', 'capability' => null];
}
$fixtureReceipt['composition']['records'] += $fixtureRecords;
$fixtureReceipt['composition']['profiles']['files']['processes'][$role]['records'] = array_merge(
    $fixtureReceipt['composition']['profiles']['files']['processes'][$role]['records'], array_keys($fixtureRecords));
$makeFixture = static function (array $receipt): array {
    $container = new Illuminate\Container\Container;
    $selection = new App\Runtime\RuntimeSelection($receipt);
    $scope = new App\Runtime\RegistrationScope;
    $container->instance(App\Runtime\RuntimeSelection::class, $selection);
    $container->instance(App\Runtime\CompositionManifest::class, new App\Runtime\CompositionManifest($selection));
    $container->instance(App\Runtime\RegistrationScope::class, $scope);
    (new Edufy\Kernel\KernelServiceProvider($container))->register();
    return [$container, $scope, $container->make(Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry::class)];
};
[$fixtureApp, $fixtureScope, $fixtureRegistry] = $makeFixture($fixtureReceipt);
$reference = ['scalar' => 1];
$fixture = new Files\RegistryCaptureProvider($fixtureApp);
$GLOBALS['registry_fixture_body'] = 0;
$GLOBALS['registry_fixture_reader'] = $resolved;
$beforeStack = spl_autoload_functions();
$fixtureScope->run($fixtureProvider, function () use ($fixture, &$reference, $app): void { $fixture->boot($reference, new Files\FilesServiceProvider($app)); });
$fixtureSnapshot = $fixtureRegistry->snapshot();
$check(count($fixtureSnapshot) === 3 && $GLOBALS['registry_fixture_body'] === 0, 'scalar/nested Closure/selected object captures admitted without body');
$reference = new stdClass;
$deny(fn () => $fixtureRegistry->resolve('fixture.scalar'), 'by-reference foreign replacement rejected before factory', 'registry-classmap-missing');
$check($GLOBALS['registry_fixture_body'] === 0 && $fixtureRegistry->snapshot() === $fixtureSnapshot, 'by-reference rejection keeps immutable descriptor and body count');
$reference = ['scalar' => null];
$check($fixtureRegistry->resolve('fixture.scalar') === $resolved && $GLOBALS['registry_fixture_body'] === 1, 'revalidated reference factory invokes once');
$check($fixtureRegistry->resolve('fixture.nested') === $resolved && $GLOBALS['registry_fixture_body'] === 2, 'nested Closure capture resolves once');
$check(spl_autoload_functions() === $beforeStack, 'capture success/failure exact loader restoration');
$resource = fopen('php://memory', 'r+');
$cycle = []; $cycle['self'] = &$cycle;
$nestedForeign = ['nested' => ['foreign' => new stdClass]];
foreach (['resource' => $resource, 'array-cycle' => $cycle, 'nested-foreign' => $nestedForeign] as $name => $capture) {
    [$negativeApp, $negativeScope, $negativeRegistry] = $makeFixture($fixtureReceipt);
    $negativeFixture = new Files\RegistryCaptureProvider($negativeApp);
    $value = null;
    $deny(fn () => $negativeScope->run($fixtureProvider, function () use ($negativeFixture, &$value, $capture): void { $negativeFixture->boot($value, $capture); }),
        'capture '.$name, match ($name) { 'resource' => 'registry-capture-resource', 'array-cycle' => 'registry-capture-depth', default => 'registry-classmap-missing' });
    $check(! isset($negativeRegistry->snapshot()['fixture.capture']) && $GLOBALS['registry_fixture_body'] === 2, 'rejected capture has no body '.$name);
}
fclose($resource);
unset($GLOBALS['registry_fixture_reader'], $GLOBALS['registry_fixture_body']);

// Preliminary source/record/hash rejection occurs before any factory body or loader.
$candidate = (new ReflectionProperty($retention, 'readers'))->getValue($retention)['files.retention.attachment-holds']['factory'];
$kernelInstance = new Edufy\Kernel\KernelServiceProvider($app);
$admit = (new ReflectionMethod($kernelInstance, 'admitRetention'))->getClosure($kernelInstance);
$realScope = fn (callable $body) => $app->registrationScope->run(Files\FilesServiceProvider::class, $body);
$foreignFactory = static function () use (&$effects) { $effects['factory']++; return null; };
$evalFactory = eval('return static function () { $GLOBALS["unexpected_factory_body"] = true; };');
foreach (['foreign-source' => $foreignFactory, 'eval-source' => $evalFactory,
    'internal-source' => Closure::fromCallable('strlen')] as $label => $factory) {
    $deny(fn () => $realScope(fn () => $admit('files.retention.attachment-holds', $readerClass, $factory)),
        'real retention '.$label, 'reflection-source');
}
$deny(fn () => $realScope(fn () => $admit('files.retention.attachment-holds', 'Files\\WrongUnloadedReader', $candidate)),
    'exact witnessed reader rejected before unknown class loader', 'reader-mismatch');
$applicationForeignScope = $candidate->bindTo($app, Files\FilesServiceProvider::class);
$deny(fn () => $realScope(fn () => $admit('files.retention.attachment-holds', $readerClass, $applicationForeignScope)),
    'exact application this with foreign owner scope', 'registry-closure-scope');
$descriptor = (new ReflectionProperty($retention, 'readers'))->getValue($retention)['files.retention.attachment-holds']['descriptor'];
foreach (['map_sha256', 'record', 'witness', 'process'] as $field) {
    $stale = $descriptor;
    $stale[$field] = $field === 'map_sha256' ? str_repeat('0', 64) : ($field === 'process' ? 'foreign-process' : []);
    $deny(fn () => $admit('files.retention.attachment-holds', $readerClass, $candidate, $stale), 'cached authority mutation '.$field,
        $field === 'map_sha256' ? 'registry-classmap-stale' : 'registry-retention-stale');
    $check($retention->snapshot() === $snapshot, 'cached mutation leaves snapshot '.$field);
}
$verifiedMap = ['entries' => $map, 'sha256' => $inventory['vendor/composer/autoload_classmap.php']];
$load = (new ReflectionMethod($kernelInstance, 'registryLoad'))->getClosure($kernelInstance);
$selection = $app->selection;
$loaderCounter = 0;
$sentinel = static function (string $class) use (&$loaderCounter): void { $loaderCounter++; };
spl_autoload_register($sentinel);
$loaderStack = spl_autoload_functions();
$deny(fn () => $load($selection, $verifiedMap, Files\RegistryBadDependency::class), 'unknown transitive dependency uses no fallback', 'registry-classmap-missing:Foreign');
$check($loaderCounter === 0 && spl_autoload_functions() === $loaderStack, 'failed declaration restores exact loader identity/order');
$GLOBALS['registry_added_loader'] = static function (): void {};
$deny(fn () => $load($selection, $verifiedMap, Files\RegistryLoaderTamper::class), 'declaration loader stack tampering rejects', 'registry-loader-stack-changed');
$check($loaderCounter === 0 && spl_autoload_functions() === $loaderStack, 'tampered declaration loader removed and original order restored');
$GLOBALS['registry_nested_load'] = fn () => $load($selection, $verifiedMap, $readerClass);
$load($selection, $verifiedMap, Files\RegistryNestedLoader::class);
$check($loaderCounter === 0 && spl_autoload_functions() === $loaderStack, 'nested window restores enclosing controlled callback then original stack');
unset($GLOBALS['registry_added_loader'], $GLOBALS['registry_nested_load']);
spl_autoload_unregister($sentinel);
class_alias($readerClass, 'Files\\RegistryReaderAlias');
$aliasMap = $verifiedMap;
$aliasMap['entries']['Files\\RegistryReaderAlias'] = $map[$readerClass];
$deny(fn () => $load($selection, $aliasMap, 'Files\\RegistryReaderAlias'), 'loaded alias cannot impersonate mapped reader', 'registry-class-alias');
$privateSql = (new ReflectionMethod($kernelInstance, 'admitSql'))->getClosure($kernelInstance);
$sqlState = (new ReflectionProperty($app->compositionTrace, 'sqlRegistrations'))->getValue($app->compositionTrace)[$sql];
$committedSql = $sqlState['entries'][Files\Infrastructure\Tenancy\FilesTenantSqlExemption::class];
foreach (['record_value', 'map_sha256', 'path', 'provider'] as $field) {
    $changed = $committedSql;
    $changed[$field] = match ($field) { 'record_value' => null, 'map_sha256' => str_repeat('0', 64), 'path' => 'Modules/Files/foreign.php', default => 'Unknown\\Provider' };
    $deny(fn () => $privateSql($committedSql['class'], $changed), 'SQL immutable descriptor mutation '.$field);
    $check($app->compositionTrace->snapshot($app)['registry_evidence']['tenant_sql_owner_exemptions'] === $proof, 'SQL mutation cannot replace committed evidence '.$field);
}
foreach (['provider', 'disposition', 'source'] as $field) {
    $changed = $app->selection->receipt;
    $changed['composition']['records']['files.tenant.sql-exemption'][$field] = match ($field) {
        'provider' => 'Other\\Provider', 'disposition' => 'declaration_only', default => ['path' => $fixturePath, 'sha256' => $inventory[$fixturePath]],
    };
    [$badContainer, $badScope] = $makeFixture($changed);
    $badKernel = new Edufy\Kernel\KernelServiceProvider($badContainer);
    $badSql = (new ReflectionMethod($badKernel, 'admitSql'))->getClosure($badKernel);
    $deny(fn () => $badScope->run(Files\FilesServiceProvider::class, fn () => $badSql($committedSql['class'])), 'invalid matching SQL record '.$field, 'registry-sql-record');
}
// Trusted publication rejection leaves both concrete storage and committed trace empty.
$rollbackApp = $makeApp();
$rollbackKernel = new Edufy\Kernel\KernelServiceProvider($rollbackApp);
$validate = (new ReflectionMethod($rollbackKernel, 'revalidateSql'))->getClosure($rollbackKernel);
$badDescriptor = $committedSql; $badDescriptor['map_sha256'] = str_repeat('0', 64);
$publisher = null;
$rollbackRegistry = new Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry($allows,
    static fn (): array => $badDescriptor, static function ($registry, array $descriptor) use (&$publisher): void { $publisher($registry, $descriptor); });
$publisher = $rollbackApp->compositionTrace->sqlPublisher($rollbackRegistry, $rollbackApp, $rollbackApp->selection, $validate);
$rollbackApp->instance(Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry::class, $rollbackRegistry);
$deny(fn () => $rollbackApp->registrationScope->run(Files\FilesServiceProvider::class, fn () => $rollbackRegistry->register($exemption)), 'actual trace publication failure rolls back registry', 'registry-classmap-stale');
$rollbackTrace = $rollbackApp->compositionTrace->snapshot($rollbackApp);
$check($rollbackRegistry->snapshot() === [] && $rollbackTrace['registry_evidence']['tenant_sql_owner_exemptions'] === ['resolved' => true, 'entries' => []], 'failed actual publisher leaves both states empty');
foreach (['wrong-source', 'inactive-record', 'missing-record', 'wrong-provider', 'provider-hash', 'missing-map-hash'] as $negative) {
    $receipt = $app->selection->receipt;
    if ($negative === 'wrong-source') { $receipt['composition']['records']['files.retention.reader.attachment-holds']['source']['path'] = 'Modules/Files/src/FilesServiceProvider.other.php'; }
    if ($negative === 'inactive-record') { $receipt['composition']['records']['files.retention.reader.attachment-holds']['disposition'] = 'declaration_only'; }
    if ($negative === 'missing-record') { unset($receipt['composition']['records']['files.retention.reader.attachment-holds']); }
    if ($negative === 'wrong-provider') { $receipt['composition']['records']['files.retention.reader.attachment-holds']['provider'] = Contingent\ContingentServiceProvider::class; }
    if ($negative === 'provider-hash') { $receipt['artifact']['files']['Modules/Files/src/FilesServiceProvider.php'] = str_repeat('0', 64); }
    if ($negative === 'missing-map-hash') { unset($receipt['artifact']['files']['vendor/composer/autoload_classmap.php']); }
    $kernelApp = new Illuminate\Container\Container;
    $selection = new App\Runtime\RuntimeSelection($receipt);
    $scope = new App\Runtime\RegistrationScope;
    $kernelApp->instance(App\Runtime\RuntimeSelection::class, $selection);
    $kernelApp->instance(App\Runtime\CompositionManifest::class, new App\Runtime\CompositionManifest($selection));
    $kernelApp->instance(App\Runtime\RegistrationScope::class, $scope);
    $kernel = new Edufy\Kernel\KernelServiceProvider($kernelApp);
    $kernel->register();
    $registry = $kernelApp->make(Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry::class);
    $deny(fn () => $scope->run(Files\FilesServiceProvider::class, fn () => $registry->register('files.retention.attachment-holds', $readerClass, $candidate)), 'preliminary '.$negative, match ($negative) {
        'provider-hash' => 'registry-source-hash', 'missing-map-hash' => 'registry-source-inventory', default => 'registry-retention-record',
    });
    $check($registry->snapshot() === [] && $effects['factory'] === 0, 'preliminary unchanged '.$negative);
}
$check($effects['db'] === 0 && $effects['factory'] === 0, 'all checks remain noDB and no rejected factory execution');

// Independent reviewer challenges against the actual private runtime mechanism.
$ownReviewStart = count($checks);
$fileCheck = (new ReflectionMethod($kernelInstance, 'registryFile'))->getClosure($kernelInstance);
$aliasReceipt = $app->selection->receipt;
$aliasReceipt['artifact']['files']['ReviewSourceAlias.php'] = $inventory['Modules/Files/src/FilesServiceProvider.php'];
$aliasSelection = new App\Runtime\RuntimeSelection($aliasReceipt);
$deny(fn () => $fileCheck($aliasSelection, 'ReviewSourceAlias.php'), 'REVIEW symlink source alias fails before include', 'registry-source-alias');
foreach (['../Modules/Files/src/FilesServiceProvider.php', 'Modules//Files/src/FilesServiceProvider.php', 'Modules/Files/./src/FilesServiceProvider.php'] as $badPath) {
    $deny(fn () => $fileCheck($selection, $badPath), 'REVIEW canonical source path '.$badPath, 'registry-source-path');
}
$mapCheck = (new ReflectionMethod($kernelInstance, 'registryMap'))->getClosure($kernelInstance);
$badHashReceipt = $app->selection->receipt;
$badHashReceipt['artifact']['files']['vendor/composer/autoload_classmap.php'] = str_repeat('A', 64);
$deny(fn () => $mapCheck(new App\Runtime\RuntimeSelection($badHashReceipt)), 'REVIEW noncanonical map hash rejects before metadata require', 'registry-source-inventory');
$foreignMapReceipt = $app->selection->receipt;
$foreignMapReceipt['artifact']['files']['vendor/composer/autoload_classmap.php'] = str_repeat('0', 64);
$deny(fn () => $mapCheck(new App\Runtime\RuntimeSelection($foreignMapReceipt)), 'REVIEW incorrect map bytes reject before metadata require', 'registry-source-hash');
$beforeOwnStack = spl_autoload_functions();
$ownLoaderCalls = 0;
spl_autoload_register($ownSentinel = static function () use (&$ownLoaderCalls): void { $ownLoaderCalls++; });
$ownExpectedStack = spl_autoload_functions();
$deny(fn () => $load($selection, ['entries' => []], 'Files\\ReviewMissing'), 'REVIEW absent exact reader map rejects before SPL window', 'registry-classmap-missing');
$check(spl_autoload_functions() === $ownExpectedStack && $ownLoaderCalls === 0, 'REVIEW absent-map failure preserves all callbacks');
spl_autoload_unregister($ownSentinel);
$check(spl_autoload_functions() === $beforeOwnStack, 'REVIEW own callback identity cleanup');
$captures = (new ReflectionMethod($kernelInstance, 'registryCaptures'))->getClosure($kernelInstance);
eval('namespace Files; final class RegistryPreloadedForeign {}');
$preloadedForeign = new Files\RegistryPreloadedForeign;
$ownSeen = [];
$deny(function () use ($captures, $preloadedForeign, $selection, $verifiedMap, &$ownSeen): void {
    $captures($preloadedForeign, $selection, $verifiedMap, 0, $ownSeen);
}, 'REVIEW selected-owner spelling with foreign loaded opcodes fails graph', 'registry-loaded-source');
$ownSeen = [];
$vendorObject = new Illuminate\Config\Repository;
$deny(function () use ($captures, $vendorObject, $selection, $verifiedMap, &$ownSeen): void {
    $captures($vendorObject, $selection, $verifiedMap, 0, $ownSeen);
}, 'REVIEW locked vendor object is conservative unsupported capture', 'registry-capture-owner');
[$ownFixtureApp, $ownFixtureScope, $ownFixtureRegistry] = $makeFixture($fixtureReceipt);
$ownReference = 1;
$ownFixture = new Files\RegistryCaptureProvider($ownFixtureApp);
$GLOBALS['registry_fixture_body'] = 0;
$GLOBALS['registry_fixture_reader'] = $resolved;
$ownFixtureScope->run($fixtureProvider, function () use ($ownFixture, &$ownReference, $app): void { $ownFixture->boot($ownReference, new Files\FilesServiceProvider($app)); });
$ownReference = $preloadedForeign;
$deny(fn () => $ownFixtureRegistry->resolve('fixture.scalar'), 'REVIEW by-reference selected-owner foreign declaration fails before body', 'registry-loaded-source');
$check($GLOBALS['registry_fixture_body'] === 0, 'REVIEW by-reference foreign-opcode replacement has zero factory effects');
unset($GLOBALS['registry_fixture_body'], $GLOBALS['registry_fixture_reader']);
$beforeMutationSnapshot = $retention->snapshot();
$ownProviderPath = $root.'/Modules/Files/src/FilesServiceProvider.php';
$ownProviderBytes = file_get_contents($ownProviderPath);
try {
    file_put_contents($ownProviderPath, $ownProviderBytes."\n");
    $deny(fn () => $retention->resolve('files.retention.attachment-holds'), 'REVIEW changed provider bytes fail cached resolve without metadata refresh', 'registry-source-hash');
    $check($retention->snapshot() === $beforeMutationSnapshot, 'REVIEW stale source leaves descriptor snapshot unchanged');
} finally { file_put_contents($ownProviderPath, $ownProviderBytes); }
$check(hash_file('sha256', $ownProviderPath) === $inventory['Modules/Files/src/FilesServiceProvider.php'] && spl_autoload_functions() === $beforeOwnStack,
    'REVIEW owned mutation restored exact bytes and loader stack');

$otherReader = new class implements Platform\Contracts\RetentionHoldReader {
    public function skipReason(string $table, string $rowId): ?string { throw new LogicException('REVIEW hold lookup forbidden'); }
};
$resultFactoryCalls = 0;
$resultRegistry = new Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry(static fn (): bool => true,
    static fn (): array => ['factory' => ['path' => __FILE__]]);
$resultRegistry->register('review.different-subtype', $readerClass, static function () use ($otherReader, &$resultFactoryCalls) {
    $resultFactoryCalls++; return $otherReader;
});
$deny(fn () => $resultRegistry->resolve('review.different-subtype'), 'REVIEW valid alternate RetentionHoldReader cannot replace witnessed reader', 'different reader');
$check($resultFactoryCalls === 1, 'REVIEW result subtype rejection invokes admitted factory exactly once');

$ownReviewAssertions = count($checks) - $ownReviewStart;

echo json_encode(['status' => 'PASS', 'review_assertions' => $ownReviewAssertions, 'assertions' => count($checks), 'runtime' => 'files', 'role' => $role, 'php' => PHP_VERSION,
    'checks' => $checks, 'effects' => $effects, 'runtime_matrix' => 'not_run', 'source_status' => 'pending'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
