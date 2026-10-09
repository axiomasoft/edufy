<?php

declare(strict_types=1);

// Actual owner-provider probe. No .env, DB, framework application boot or network.
$base = dirname(__DIR__, 4);
$vendorBase = getenv('FILES_A2_VENDOR_BASE') ?: $base.'/vendor';
require $vendorBase.'/composer/ClassLoader.php';
$loader = new Composer\Autoload\ClassLoader;
foreach (require $vendorBase.'/composer/autoload_psr4.php' as $prefix => $paths) {
    $allowed = array_values(array_filter($paths, static fn (string $path): bool => str_starts_with($path, $vendorBase.'/')));
    if ($allowed !== []) {
        $loader->addPsr4($prefix, $allowed);
    }
}
foreach (require $vendorBase.'/composer/autoload_classmap.php' as $class => $path) {
    if (str_starts_with($path, $vendorBase.'/')) {
        $loader->addClassMap([$class => $path]);
    }
}
$loader->addPsr4('Files\\', $base.'/modules/files/Files/src');
$loader->addPsr4('App\\Runtime\\', $base.'/app/Runtime');
$kernel = json_decode(file_get_contents($base.'/architecture/manifests/kernel.json'), true, flags: JSON_THROW_ON_ERROR);
foreach ($kernel['files'] as $file) {
    $loader->addClassMap([$file['class'] => $base.'/'.$file['source']['path']]);
}
$loader->addClassMap(['Platform\\Contracts\\RetentionDays' => $base.'/packages/contracts/platform/src/RetentionDays.php']);
$loader->register();
foreach (require $vendorBase.'/composer/autoload_files.php' as $path) {
    if (str_starts_with($path, $vendorBase.'/')) {
        require_once $path;
    }
}
$foreignAttempts = [];
spl_autoload_register(static function (string $class) use (&$foreignAttempts, $loader): void {
    if ($loader->findFile($class) === false && preg_match('/^(Identity|Contingent|Government|SchoolOrg|Platform|Clubs|Marketplace|Journal|Social|Messenger)\\\\/', $class)) {
        $foreignAttempts[] = $class;
        throw new LogicException('Foreign autoload attempt: '.$class);
    }
}, true, true);

use App\Runtime\CapabilityUnavailable;
use App\Runtime\CompositionManifest;
use App\Runtime\RegistrationScope;
use App\Runtime\RuntimeSelection;
use Edufy\Kernel\KernelServiceProvider;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry;
use Files\Contracts\AntivirusScanner;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachmentKind;
use Files\Contracts\FileData;
use Files\Contracts\FileVisibility;
use Files\Contracts\ScanStatus;
use Files\FilesServiceProvider;
use Files\Infrastructure\Lifecycle\FileRetentionSqlGuard;
use Files\Infrastructure\Tenancy\FilesTenantSqlExemption;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

$fragment = json_decode(file_get_contents($base.'/architecture/composition/files.json'), true, flags: JSON_THROW_ON_ERROR);
$records = array_column($fragment['records'], null, 'id');
$process = getenv('FILES_A2_PROCESS') ?: 'http';
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base.'/modules/files/Files')) as $path) {
    if ($path->isFile() && $path->getExtension() === 'php') {
        $files[substr($path->getPathname(), strlen($base) + 1)] = hash_file('sha256', $path->getPathname());
    }
}
$selection = new RuntimeSelection(['runtime' => 'files', 'process' => $process, 'base_path' => $base,
    'context' => 'test', 'artifact' => ['files' => $files],
    'composition' => ['records' => $records, 'capabilities' => $fragment['capabilities'],
        'profiles' => ['files' => ['modules' => ['Files'], 'processes' => [$process => ['records' => array_keys($records)]]]]]]);
$app = new Container;
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance(RuntimeSelection::class, $selection);
$app->instance(CompositionManifest::class, new CompositionManifest($selection));
$fixtureWriterKey = new stdClass;
$scope = new RegistrationScope($fixtureWriterKey);
$app->instance(RegistrationScope::class, $scope);
$app->instance('config', new Illuminate\Config\Repository(['edufy-files' => ['scanner' => ['skipped_reason' => null]]]));
$app->instance('events', new Dispatcher($app));
$migrationConnections = new Illuminate\Database\ConnectionResolver;
$migrationRepository = new Illuminate\Database\Migrations\DatabaseMigrationRepository($migrationConnections, 'migrations');
$app->singleton('migrator', fn () => new Illuminate\Database\Migrations\Migrator(
    $migrationRepository, $migrationConnections, new Illuminate\Filesystem\Filesystem, $app['events'],
));
$effects = array_fill_keys(['constructor', 'callback', 'serialize', 'unserialize', 'failed', 'db', 'network', 'dispatch'], 0);
foreach (['db', 'db.schema', Illuminate\Contracts\Filesystem\Factory::class] as $target) {
    $app->bind($target, static function () use (&$effects): never {
        $effects['db']++;
        throw new LogicException('Execution dependency resolved before admission.');
    });
}
$checks = 0;
$check = static function (bool $condition, string $name) use (&$checks): void {
    $checks++;
    if (! $condition) {
        throw new LogicException('FAIL: '.$name);
    }
};
$cases = [];
$unavailable = static function (string $case, string $capability, callable $invoke) use (&$cases, &$foreignAttempts, &$effects, $check): void {
    $attempts = count($foreignAttempts);
    $before = $effects;
    try {
        $invoke();
        throw new LogicException('Expected unavailable: '.$case);
    } catch (CapabilityUnavailable $exception) {
        $check($exception->operation === $capability && $exception->owner === 'files', $case.' named outcome');
        $check(count($foreignAttempts) === $attempts && $effects === $before, $case.' zero effects and foreign autoload');
        $cases[$case] = ['exception' => $exception::class, 'envelope' => $exception->envelope(),
            'foreign_autoload_attempts' => count($foreignAttempts) - $attempts, 'effects' => $effects];
    }
};
$scope->run($fixtureWriterKey, KernelServiceProvider::class, 'register', fn () => (new KernelServiceProvider($app))->register());
$provider = new FilesServiceProvider($app);
$scope->run($fixtureWriterKey, FilesServiceProvider::class, 'register', fn () => $provider->register());
$registry = $app->make(AttachableRegistry::class);
$check($registry instanceof Files\Infrastructure\Registry\AttachableRegistryImpl, 'actual local registry binding');
$check($app->make(Files\Contracts\UploadFile::class) instanceof Files\Application\UploadFile, 'actual upload binding');
$check($app->make(Files\Contracts\AttachFile::class) instanceof Files\Application\AttachFile, 'actual attach binding');
$check($app->make(Files\Contracts\HasAttachment::class) instanceof Files\Application\AttachFile, 'actual has-attachment alias');
$file = new FileData('file', null, 'actor', 'local', 'key', 'name', 'text/plain', 1,
    AttachmentKind::Document, ScanStatus::Pending, FileVisibility::Participants, null, null, null, null, null);
$scanner = $app->make(AntivirusScanner::class);
$check($scanner instanceof Files\Infrastructure\Scan\PendingByDefaultScanner, 'actual production scanner binding');
$check($scanner->scan($file) === ScanStatus::Pending, 'default scanner stays Pending');
$app['config']->set('edufy-files.scanner.skipped_reason', 'explicit-test-reason');
$check($scanner->scan($file) === ScanStatus::Skipped, 'explicit skipped reason stays Skipped, never Clean');
$app['config']->set('edufy-files.scanner.skipped_reason', null);
foreach ([
    Files\Contracts\ResolveDownload::class => 'files.attachments.owner-contract',
    Files\Application\ResolveDownload::class => 'files.attachments.owner-contract',
    Files\Contracts\PublishFile::class => 'files.attachments.owner-contract',
    Files\Application\PublishFile::class => 'files.attachments.owner-contract',
    Files\Infrastructure\Lifecycle\FileRetentionPolicy::class => 'files.retention.settings',
    Files\Infrastructure\Erasure\FileErasureHandler::class => 'files.erasure.coordinator',
] as $target => $capability) {
    $unavailable('container.make.'.$target, $capability, fn () => $app->make($target));
    if (str_starts_with($target, 'Files\\Application\\') || str_contains($target, 'FileRetentionPolicy') || str_contains($target, 'FileErasureHandler')) {
        $unavailable('container.build.'.$target, $capability, fn () => $app->build($target));
    }
}
$unavailable('direct.resolve-constructor', 'files.attachments.owner-contract', fn () => new Files\Application\ResolveDownload($registry, $app->make(CompositionManifest::class)));
$unavailable('direct.publish-constructor', 'files.attachments.owner-contract', fn () => new Files\Application\PublishFile($registry, $app->make(CompositionManifest::class)));
$unavailable('direct.retention-constructor', 'files.retention.settings', fn () => new Files\Infrastructure\Lifecycle\FileRetentionPolicy($app->make(CompositionManifest::class)));
$unavailable('direct.erasure-constructor', 'files.erasure.coordinator', fn () => new Files\Infrastructure\Erasure\FileErasureHandler($app->make(CompositionManifest::class)));
$app->alias(Files\Contracts\ResolveDownload::class, 'files.test.download-alias');
$unavailable('container.alias.download', 'files.attachments.owner-contract', fn () => $app->make('files.test.download-alias'));
$app->bind('files.test.nested-download', fn () => $app->make(Files\Contracts\ResolveDownload::class));
$unavailable('container.nested.download', 'files.attachments.owner-contract', fn () => $app->make('files.test.nested-download'));
// Challenge method admission even if a caller bypasses the guarded constructor.
foreach ([
    Files\Application\ResolveDownload::class => ['files.attachments.owner-contract', 'resolve', ['file', 'actor']],
    Files\Application\PublishFile::class => ['files.attachments.owner-contract', 'publish', ['file', 'actor']],
    Files\Infrastructure\Lifecycle\FileRetentionPolicy::class => ['files.retention.settings', 'purge', [new Carbon\CarbonImmutable('2026-10-08')]],
    Files\Infrastructure\Erasure\FileErasureHandler::class => ['files.erasure.coordinator', 'erase', ['actor']],
] as $class => [$capability, $method, $arguments]) {
    $instance = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($class, 'manifest'))->setValue($instance, $app->make(CompositionManifest::class));
    $unavailable('method.constructor-bypass.'.$method, $capability, fn () => $instance->$method(...$arguments));
}
$visibility = new class implements Files\Contracts\AttachableVisibility {
    public function canView(FileData $file, string $actorId): bool { return $actorId === $file->uploadedBy; }
    public function canPublish(FileData $file, string $actorId): bool { return false; }
};
$registry->register('Files\\OwnedCarrier', fn () => $visibility);
$check($registry->has('Files\\OwnedCarrier'), 'same-owner carrier remains registered');
$check($registry->visibilityFor('Files\\OwnedCarrier')->canView($file, 'actor'), 'same-owner policy remains actual');
$check(! $registry->visibilityFor('Files\\OwnedCarrier')->canView($file, 'other'), 'same-owner policy rejects other actor');
$check(! $registry->isArchived('Files\\OwnedCarrier', 'id'), 'no invented archive authorization');
$check($registry->namedFileReferences() === [], 'no invented remote named references');
$check(! $app->make(Files\Contracts\ArchiveAttachments::class)->archiveFileIfArchived('Files\\OwnedCarrier', 'id', 'file'), 'same-owner unarchived path remains active');
try {
    $registry->register('Files\\OwnedCarrier', fn () => $visibility);
    throw new LogicException('Duplicate registration accepted.');
} catch (LogicException $exception) {
    $check(str_contains($exception->getMessage(), 'уже зарегистрирован'), 'local duplicate invariant');
}
$unavailable('registry.callback.unowned-internal', 'files.attachments.owner-contract', fn () => $registry->register('Files\\OtherCarrier', Closure::fromCallable('strval')));
$staleReceipt = $selection->receipt;
$staleReceipt['artifact']['files']['modules/files/Files/tests/a2-composition.php'] = str_repeat('0', 64);
$staleManifest = new CompositionManifest(new RuntimeSelection($staleReceipt));
$staleRegistry = new Files\Infrastructure\Registry\AttachableRegistryImpl(new Files\Infrastructure\Composition\AttachmentOwnerAdmission($staleManifest));
$unavailable('registry.callback.stale-source-hash', 'files.attachments.owner-contract', fn () => $staleRegistry->register('Files\\StaleCarrier', fn () => $visibility));
$foreign = 'Contingent\\Domain\\Models\\StaffVerification';
$unavailable('registry.register.foreign', 'files.attachments.owner-contract', fn () => $registry->register($foreign, function () use (&$effects) { $effects['callback']++; throw new LogicException('Callback executed.'); }));
$unavailable('registry.has.foreign', 'files.attachments.owner-contract', fn () => $registry->has($foreign));
$unavailable('registry.visibility.foreign', 'files.attachments.owner-contract', fn () => $registry->visibilityFor($foreign));
$unavailable('registry.archive.foreign', 'files.attachments.owner-contract', fn () => $registry->isArchived($foreign, 'id'));
foreach ([
    'attach' => fn () => $app->make(Files\Contracts\AttachFile::class)->attach('file', $foreign, 'id'),
    'has-attachment' => fn () => $app->make(Files\Contracts\HasAttachment::class)->hasAttachment($foreign, 'id'),
    'replace' => fn () => $app->make(Files\Contracts\ReplaceAttachments::class)->replace($foreign, 'id', []),
    'archive' => fn () => $app->make(Files\Contracts\ArchiveAttachments::class)->archive($foreign, 'id'),
    'archive-single' => fn () => $app->make(Files\Contracts\ArchiveAttachments::class)->archiveFileIfArchived($foreign, 'id', 'file'),
    'archive-release' => fn () => $app->make(Files\Contracts\ArchiveAttachments::class)->releaseExpired($foreign, 'id'),
    'retention-hold' => fn () => $app->make(Files\Contracts\AttachmentRetentionFacts::class)->hasLegalHold($foreign, 'id'),
    'retention-finalized' => fn () => $app->make(Files\Contracts\AttachmentRetentionFacts::class)->hasFinalizedAttachment($foreign, 'id'),
    'retention-skip' => fn () => $app->make(Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class)->skipReason($foreign, 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'),
] as $case => $invoke) {
    $unavailable('actual.'.$case, 'files.attachments.owner-contract', $invoke);
}
$exemption = new FilesTenantSqlExemption;
$frames = [['class' => Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class, 'function' => 'hasLegalHold']];
$check($exemption->bypassesSelect('att_files', $frames), 'local exact retention fact exemption');
$check(! $exemption->bypassesSelect('users', $frames), 'exemption cannot grant a foreign table');
$guard = new FileRetentionSqlGuard;
$guard->check('select * from att_files');
try {
    $guard->check('update att_files set expires_at = now()');
    throw new LogicException('Guard did not reject lifecycle write.');
} catch (LogicException $exception) {
    $check(str_starts_with($exception->getMessage(), 'File lifecycle fields'), 'real SQL guard rejects unowned lifecycle writes');
}
$registries = [];
$boot = 'not_run_registration_only';
if (! in_array('--registration-only', $argv, true)) {
    $scope->run($fixtureWriterKey, FilesServiceProvider::class, 'boot', fn () => $provider->boot());
    $registries['lifecycle'] = $app->make(LocalLifecycleRegistry::class)->snapshot();
    $registries['retention_readers'] = $app->make(LocalRetentionReaderRegistry::class)->snapshot();
    $check($registries['lifecycle']['policies'][Files\Domain\Models\File::class] === Files\Infrastructure\Lifecycle\FileRetentionPolicy::class, 'real local policy descriptor');
    $check(isset($registries['lifecycle']['erasures']['att_files']), 'real local erasure descriptor');
    $check($registries['retention_readers']['files.retention.attachment-holds']['execution_resolved'] === false, 'reader boot remains lazy');
    $check(! $app->resolved(Files\Infrastructure\Lifecycle\FileRetentionPolicy::class), 'pending policy not constructed at boot');
    $check(count($app['events']->getRawListeners()[Illuminate\Database\Events\ConnectionEstablished::class]) === 1, 'actual named SQL event registration');
    $expectedPaths = $process === 'console' ? [$base.'/modules/files/Files/database/migrations'] : [];
    $check($app->make('migrator')->paths() === $expectedPaths, 'actual role-specific migration registration');
    $connection = new Illuminate\Database\Connection(static fn () => throw new LogicException('PDO forbidden.'));
    $app['events']->dispatch(new Illuminate\Database\Events\ConnectionEstablished($connection));
    $callbacks = (new ReflectionProperty($connection, 'beforeExecutingCallbacks'))->getValue($connection);
    $check(count($callbacks) === 1, 'real ConnectionEstablished handler installs exactly one SQL callback');
    $callbacks[0]('select * from att_files');
    try {
        $callbacks[0]('update att_files set expires_at = now()');
        throw new LogicException('Actual registered SQL callback did not reject lifecycle write.');
    } catch (LogicException $exception) {
        $check(str_starts_with($exception->getMessage(), 'File lifecycle fields'), 'actual registered SQL callback guards writes before PDO');
    }
    $boot = 'invoked_actual_provider';
}
$check($foreignAttempts === [] && array_sum($effects) === 0, 'zero forbidden effects overall');
$check($loader->findFile('Identity\\Domain\\Models\\User') === false, 'foreign class not present in authoritative probe loader');
$foreignSourceAbsent = ! is_file($base.'/modules/identity/Identity/src/Domain/Models/User.php')
    && ! is_file($base.'/modules/platform/Platform/src/Domain/Models/AuditLog.php')
    && ! is_file($base.'/modules/school/Contingent/src/Domain/Models/StaffVerification.php');
if (in_array('--require-foreign-absent', $argv, true)) {
    $check($foreignSourceAbsent, 'foreign source physically absent in staged probe tree');
}
echo json_encode(['status' => 'PASS', 'scope' => 'A2_Files_owner_provider_probe_not_full_artifact_matrix', 'php' => PHP_VERSION,
    'process' => $process, 'assertions' => $checks, 'provider' => FilesServiceProvider::class,
    'register' => 'invoked_actual_provider', 'boot' => $boot, 'binding_targets' => array_keys($app->getBindings()),
    'registries' => $registries, 'migration_paths' => $app->make('migrator')->paths(),
    'cases' => $cases, 'foreign_autoload_attempts' => $foreignAttempts,
    'effects' => $effects, 'foreign_source_absent' => $foreignSourceAbsent,
    'effect_observation_limit' => 'Callback and execution-dependency resolution traps; generic source-harness full effect instrumentation pending.',
    'db_tests' => 'not_run'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
