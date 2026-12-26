<?php

declare(strict_types=1);

namespace Files\Infrastructure\Providers;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\PostgresIdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Files\Application\Downloads\DownloadDenied;
use Files\Application\Downloads\ServeReceipt;
use Files\Application\ExactVersion\BindExactVersionFile;
use Files\Application\ExactVersion\ReconcileExactVersionReceipt;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Ports\Ai\AiRunClientPort;
use Files\Application\Ports\Identity\RunDelegationPort;
use Files\Application\Ports\Platform\DataLifecycleRegistry;
use Files\Application\Prepare\PreparedStatus;
use Files\Application\Recovery\VerifyFileRecovery;
use Files\Application\ScopeTenant;
use Files\Application\Uploads\AcceptBytes;
use Files\Contracts\ArchiveAttachments;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachFile;
use Files\Contracts\AttachmentRetentionFacts;
use Files\Contracts\ConditionalFileWrite;
use Files\Contracts\ExactVersion\ExactVersionBindingPort;
use Files\Contracts\FileBytes;
use Files\Contracts\HasAttachment;
use Files\Contracts\Hold;
use Files\Contracts\PublishFile;
use Files\Contracts\ReadableFileBytes;
use Files\Contracts\ReleaseHold;
use Files\Contracts\ReplaceAttachments;
use Files\Contracts\ResolveDownload;
use Files\Contracts\UploadFile;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
use Files\Domain\Models\WireCommand;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Files\Infrastructure\Clients\HttpCanonicalActor;
use Files\Infrastructure\Clients\HttpObjectPermission;
use Files\Infrastructure\Clients\WireCaller;
use Files\Infrastructure\Composition\RegisterFileSqlGuard;
use Files\Infrastructure\Erasure\FileErasureHandler;
use Files\Infrastructure\FilesDocumentActivity;
use Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader;
use Files\Infrastructure\Lifecycle\FileBytePurge;
use Files\Infrastructure\Lifecycle\FileRetentionPolicy;
use Files\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Files\Infrastructure\Registry\AttachableRegistryImpl;
use Files\Infrastructure\Storage\FilesDisk;
use Files\Infrastructure\Tenancy\FilesTenantSqlExemption;
use Files\Infrastructure\Tenancy\FilesVaulterCarrierRule;
use Files\Infrastructure\Unavailable\Domain\UnavailableExactVersionBinding;
use Files\Infrastructure\Vaulter\Ai;
use Files\Infrastructure\Vaulter\DeterministicTestScanner;
use Files\Infrastructure\Vaulter\EdufyKeyManagementPort;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Files\Infrastructure\Vaulter\Gating;
use Files\Infrastructure\Vaulter\LegalHoldLockService;
use Files\Infrastructure\Vaulter\MigrationDeferredScanner;
use Files\Infrastructure\Vaulter\S3DirectContentUrlSigner;
use Files\Infrastructure\Vaulter\Sheets\CsvFormulaInjectionSanitizer;
use Files\Infrastructure\Vaulter\VaulterFileBytes;
use Files\Infrastructure\Vaulter\VaulterFileCustody;
use Files\Infrastructure\Vaulter\VaulterQueueHandler;
use Files\Presentation\Console\VerifyRecoveryCommand;
use Files\Presentation\Internal\CommerceAssetsGrantHandler;
use Files\Presentation\Internal\DocumentVaultHandlers;
use Files\Presentation\Internal\FilesHandlers;
use Files\Presentation\Internal\ReferenceVisibilityHandler;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Auth\User;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Vaulter\Ai\Core\Contracts\CallContextResolver;
use Vaulter\Ai\Core\Contracts\HostPolicy;
use Vaulter\Ai\Core\Contracts\LlmPort;
use Vaulter\Ai\Core\Contracts\RunContextResolver;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Registry\OfficeRegistry;
use Vaulter\Collaboration\Contracts\HostUserResolver;
use Vaulter\Collaboration\HocuspocusCollaborationDriver;
use Vaulter\Collaboration\Http\Controllers\Collaboration\HubCommandController;
use Vaulter\Contracts\Tenancy\ResolvesOwnerTenant;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Laravel\VaulterPluginRegistrar;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Content\ClamAvContentScanner;
use Vaulter\Media\Contracts\Cas\BlobPins;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;
use Vaulter\Media\Encryption\KeyManagementPort;
use Vaulter\Modules\PluginModuleSpec;
use Vaulter\Modules\WithModuleRuntime;
use Vaulter\Sheets\Contracts\WorkbookExchangeRuntime;
use Vaulter\Sheets\Contracts\WorkbookRecoveryContext;
use Vaulter\Sheets\Realtime\SheetsRealtimeModule;
use Vaulter\Sheets\Realtime\WorkbookRoomDriver;
use Vaulter\Sheets\Realtime\WorkbookRoomSession;
use Vaulter\Sheets\SheetsModule;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
abstract class FilesServiceProviderRegistration extends ServiceProvider
{
    public function register(): void
    {
        $this->registerSatellites();
        $this->app->scoped(FileBytes::class, VaulterFileBytes::class);
        $this->app->singleton(FilesDisk::class);
        $this->app->alias(FileBytes::class, ReadableFileBytes::class);
        $this->app->bind(ConditionalFileWrite::class, FilesDisk::class);
        $this->app->bind(FileBytePurge::class);
        $this->app->scoped(EdufyVaulterTenantResolver::class);
        $this->app->alias(EdufyVaulterTenantResolver::class, ResolvesOwnerTenant::class);
        $this->app->singleton(KeyManagementPort::class, EdufyKeyManagementPort::class);
        $this->app->scoped(DeterministicTestScanner::class);
        $this->app->bind(DirectContentUrlSigner::class, S3DirectContentUrlSigner::class);
        VaulterPluginRegistrar::register($this->app, FilesDocumentActivityPlugin::class);
        // axiomasoft/vaulter-sheets only calls offerModule() and omits Packman facet registration.
        VaulterPluginRegistrar::register($this->app, SheetsModule::class);
        VaulterPluginRegistrar::register($this->app, SheetsRealtimeModule::class);
        if ($this->app->environment('production')) {
            $command = $_SERVER['argv'][1] ?? '';
            $migrating = $this->app->runningInConsole() && in_array($command, [
                'migrate',
                'migrate:reset',
                'migrate:rollback',
                'migrate:status',
                'migrate:fresh',
            ], true);
            config(['vaulter-drive.scan.scanner' => $migrating ? MigrationDeferredScanner::class : ClamAvContentScanner::class]);
        } else {
            $scanner = $this->app->make(DeterministicTestScanner::class);
            config([
                'vaulter-drive.scan.scanner' => DeterministicTestScanner::class,
                'vaulter-drive.scan.scanner_key' => $scanner->key(),
                'vaulter-drive.scan.scanner_version' => $scanner->version(),
            ]);
        }
        $this->app->scoped(VaulterFileCustody::class, fn ($app) => new VaulterFileCustody(
            $app->make(ContentStore::class), $app->make(MediaOptions::class)->disk(),
            $app->make(BlobStore::class), $app->make(BlobPins::class), $app->make(VaulterDatabase::class),
            $app->make(EdufyVaulterTenantResolver::class), $app->make(ContentScanner::class),
        ));
        $this->app->bind(AcceptBytes::class, fn ($app) => new AcceptBytes(
            $app->make(VaulterFileCustody::class)->accept(...), $app->make(ScopeTenant::class), $app->make(ReadableFileBytes::class),
        ));
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/storage.php', 'files.storage');
        $this->mergeConfigFrom(dirname(__DIR__, 3).'/config/wire.php', 'files.wire');
        if (! config()->has('filesystems.disks.files')) {
            $storage = config('files.storage');
            $options = $storage['driver'] === 'local' ? ['root' => $storage['local_root']]
                : [...$storage['s3'], 'root' => $storage['s3']['prefix']];
            config(['filesystems.disks.files' => ['driver' => $storage['driver'], 'throw' => true, ...$options]]);
        }
        $this->registerUnavailableAdapters();
        $this->app->singleton(ContractCatalog::class, fn (): ContractCatalog => new ContractCatalog($this->contractsDir()));
        $this->app->singleton(CredentialStore::class, function (): CredentialStore {
            $entries = config('files.wire.credentials');

            return new CredentialStore('files', is_array($entries) ? $entries : [], $this->app->environment('production'));
        });
        $this->app->singleton(IdempotencyRegistry::class, fn () => new PostgresIdempotencyRegistry(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            inTransaction: static fn (): bool => DB::transactionLevel() > 0,
            transaction: static fn (callable $operation) => DB::transaction($operation),
            table: (new WireCommand)->getTable(), owner: 'files',
        ));
        $this->app->when([StatutoryRetentionCalculator::class, LegalHoldLockService::class])
            ->needs('$configuredMinYears')->give(fn () => (int) config('files.vaulter.retention.accounting_min_years', 5));
        $this->app->singleton(WireKernel::class, function (): WireKernel {
            $catalog = $this->app->make(ContractCatalog::class);
            $handlers = new HandlerRegistry($catalog, 'files');
            $handler = $this->app->make(FilesHandlers::class);
            // Authorization prepares current remote facts before the registry transaction. Each local handler gets a
            // savepoint: a terminal rejection rolls back its partial effects before WireKernel remembers that outcome.
            $handlers->bind('files.uploads.create', fn ($request) => DB::transaction(fn () => $handler->createUpload($request)), fn ($request): string => $handler->authorizeCommand($request));
            $handlers->bind('files.attachments.prepare', fn ($request) => DB::transaction(fn () => $handler->prepare($request)), fn ($request): string => $handler->authorizeCommand($request));
            $handlers->bind('files.attachments.status', fn ($request) => $this->app->make(PreparedStatus::class)->query($request));
            $handlers->bind('files.downloads.authorize', fn ($request) => $handler->authorizeDownload($request));
            $handlers->bind('files.references.visibility', fn ($request) => $this->app->make(ReferenceVisibilityHandler::class)->check($request));
            $handlers->bind('files.attach_file.attach', fn ($request) => DB::transaction(fn () => $handler->attach($request)), fn ($request): string => $handler->authorizeCommand($request));
            $handlers->bind('files.replace_attachments.replace', fn ($request) => DB::transaction(fn () => $handler->replace($request)), fn ($request): string => $handler->authorizeCommand($request));
            $handlers->bind('files.archive_attachments.archive', fn ($request) => DB::transaction(fn () => $handler->archive($request)), fn ($request): string => $handler->authorizeCommand($request));
            $handlers->bind('files.archive_attachments.archive_file_if_archived', fn ($request) => DB::transaction(fn () => $handler->archiveFileIfArchived($request)), fn ($request): string => $handler->authorizeCommand($request));
            $handlers->bind('files.archive_attachments.release_expired', fn ($request) => DB::transaction(fn () => $handler->releaseExpired($request)), fn ($request): string => $handler->authorizeCommand($request));
            $handlers->bind('files.has_attachment.has_attachment', fn ($request) => $handler->hasAttachment($request));

            $this->app->make(DocumentVaultHandlers::class)->bind($handlers);
            $this->app->make(CommerceAssetsGrantHandler::class)->bind($handlers);

            return new WireKernel(
                catalog: $catalog,
                owner: 'files',
                credentials: $this->app->make(CredentialStore::class),
                handlers: $handlers,
                registry: $this->app->make(IdempotencyRegistry::class),
                reporter: static function (string $event, array $context): void {
                    if (getenv('EDUFY_GDET_DIAGNOSTIC') === '1' && getenv('APP_ENV') === 'testing'
                        && getenv('EDUFY_TEST_SERVICE') === 'files' && ($context['operation'] ?? null) === 'files.attachments.prepare') {
                        error_log('gdet.files.failure '.json_encode([
                            'event' => $event, 'operation_id' => $context['operation_id'] ?? null,
                            'failure' => $context['failure'] ?? null, 'code' => $context['code'] ?? null,
                            'exception' => $context['exception'] ?? null, 'sqlstate' => $context['sqlstate'] ?? null,
                        ], JSON_THROW_ON_ERROR));
                    }
                },
            );
        });
        $this->app->scoped(CommerceAssetsGrantHandler::class);
        $this->app->bind(ObjectPermission::class, HttpObjectPermission::class);
        $this->app->bind(CanonicalActor::class, HttpCanonicalActor::class);
        $this->app->scoped(abstract: ReplaceAttachments::class, concrete: \Files\Application\ReplaceAttachments::class);
        $this->app->singleton(abstract: AttachableRegistry::class, concrete: AttachableRegistryImpl::class);
        $this->app->bind(abstract: UploadFile::class, concrete: \Files\Application\UploadFile::class);
        $this->app->bind(abstract: AttachFile::class, concrete: \Files\Application\AttachFile::class);
        $this->app->bind(abstract: ArchiveAttachments::class, concrete: \Files\Application\ArchiveAttachments::class);
        $this->app->bind(abstract: ResolveDownload::class, concrete: \Files\Application\ResolveDownload::class);
        $this->app->bind(abstract: PublishFile::class, concrete: \Files\Application\PublishFile::class);
        $this->app->bind(abstract: Hold::class, concrete: \Files\Application\Hold::class);
        $this->app->bind(abstract: ReleaseHold::class, concrete: \Files\Application\ReleaseHold::class);
        $this->app->bind(abstract: HasAttachment::class, concrete: \Files\Application\AttachFile::class);
        $this->app->scoped(abstract: AttachmentRetentionFacts::class, concrete: AttachmentRetentionHoldReader::class);
        $this->app->bind(abstract: \Files\Application\ResolveDownload::class, concrete: \Files\Application\ResolveDownload::class);
        $this->app->bind(abstract: \Files\Application\PublishFile::class, concrete: \Files\Application\PublishFile::class);
        $this->app->bind(abstract: FileRetentionPolicy::class, concrete: FileRetentionPolicy::class);
        $this->app->bind(abstract: FileErasureHandler::class, concrete: FileErasureHandler::class);
        foreach ([
            ResolveDownload::class => 'files.attachments.owner-contract',
            \Files\Application\ResolveDownload::class => 'files.attachments.owner-contract',
            PublishFile::class => 'files.attachments.owner-contract',
            \Files\Application\PublishFile::class => 'files.attachments.owner-contract',
            FileRetentionPolicy::class => 'files.retention.settings',
            FileErasureHandler::class => 'files.erasure.coordinator',
        ] as $abstract => $capability) {
            $this->app->beforeResolving($abstract, function () use ($capability): void {
                ServiceCatalog::requireCapability($capability);
            });
        }
    }

    private function registerSatellites(): void
    {
        // The hub subscribes to the literal upstream control channel, without Laravel's application key prefix.
        $redis = config('database.redis.default', []);
        config(['database.redis.files_collaboration' => array_replace($redis, ['prefix' => ''])]);
        $this->app->extend(WorkbookExchangeRuntime::class,
            static fn ($runtime) => new CsvFormulaInjectionSanitizer($runtime));
        $this->app->scoped(Gating\TenantFeatureEntitlementPort::class, fn ($app) => new Gating\TenantFeatureEntitlementPort(
            $app->make(WireCaller::class)->client('commerce'),
        ));
        $this->app->extend(HostUserResolver::class, static fn () => new Gating\RoomPrincipalResolver);
        $this->app->scoped(HostPolicy::class, Ai\TarifflerVaulterAiHostPolicy::class);
        $this->app->bind(Ai\RunLeaseRenewer::class, Ai\DatabaseRunLeaseRenewer::class);
        $this->app->bind(Ai\SignedRateCardPricingReader::class, Ai\FileRateCardPricingReader::class);
        $this->app->bind(WorkbookRecoveryContext::class, Ai\FilesWorkbookRecoveryContext::class);
        $this->app->bind(Ai\RunDelegationStore::class, Ai\EncryptedRunDelegationStore::class);
        $this->app->bind(Ai\VaulterAiTurnAttemptStore::class, Ai\DatabaseTurnAttempts::class);
        $this->app->bind(RunContextResolver::class, Ai\DatabaseTurnAttempts::class);
        $this->app->bind(CallContextResolver::class, Gating\OfficeHttpContext::class);
        $this->app->bind(Ai\OfficeRunQueueDispatcher::class, Ai\LaravelOfficeRunQueueDispatcher::class);
        $this->app->scoped(Ai\FilesRunDelegationCredentialProvider::class, fn ($app) => new Ai\FilesRunDelegationCredentialProvider(
            $app->make(Ai\RunDelegationStore::class),
            $app->make(WireCaller::class)->client('identity') ?? throw OfficeException::temporarilyUnavailable('identity.unavailable'),
        ));
        foreach ([Ai\ActorCredentialProvider::class, Ai\RunDelegationRevoker::class, RunDelegationPort::class] as $port) {
            $this->app->alias(Ai\FilesRunDelegationCredentialProvider::class, $port);
        }
        $this->app->scopedIf(LlmPort::class, static function ($app, array $parameters) {
            return new Ai\EdufyControLlmPort(
                Ai\EdufyControLlmPort::wireClient($app->make(ContractCatalog::class)),
                $app->make(Ai\VaulterAiTurnAttemptStore::class), $app->make(Ai\ActorCredentialProvider::class),
                $parameters['identity'] ?? null, $parameters['schoolId'] ?? '', $parameters['actorId'] ?? '',
                emitServiceContext: true,
            );
        });
        $this->app->alias(LlmPort::class, AiRunClientPort::class);
        $this->app->when(Ai\EdufyResumableOfficeExecutor::class)->needs('$portFactory')->give(fn () => fn ($context, $identity) => $this->app->makeWith(LlmPort::class, [
            'identity' => $identity, 'schoolId' => $context->tenantId,
            'actorId' => Ai\OfficeRunDispatcher::extractActorUuid($context->effectiveSubject),
        ]));
        $this->app->resolving(OfficeRegistry::class, static function (OfficeRegistry $registry, $app): void {
            $registry->registerLazyExecutor(Ai\EdufyResumableOfficeExecutor::KEY, fn () => $app->make(Ai\EdufyResumableOfficeExecutor::class));
        });

        foreach ([HocuspocusCollaborationDriver::class => 'vaulter.collab.realtime', WorkbookRoomDriver::class => 'vaulter.sheets.realtime'] as $driver => $feature) {
            $this->app->bind($driver, fn ($app) => new Gating\TariffGatedCollaborationProtocolDriver(
                $app->build($driver), $app->make(Gating\TenantFeatureEntitlementPort::class), $feature,
            ));
        }
        // The owner callbacks require their concrete type. The dedicated workbook session
        // route checks the sheets tariff before its transaction and token issuance.
        $this->app->when(WorkbookRoomSession::class)->needs(WorkbookRoomDriver::class)
            ->give(fn ($app) => $app->build(WorkbookRoomDriver::class));
        $this->app->when(HubCommandController::class)->needs(HocuspocusCollaborationDriver::class)
            ->give(fn ($app) => $app->build(HocuspocusCollaborationDriver::class));
    }

    public function boot(): void
    {
        if (config('vaulter-ai.database.connection') !== config('vaulter.database.connection')
            || config('packman.schema.auto_load_migrations') !== false) {
            throw new \LogicException('Files satellites require one host-managed Vaulter connection.');
        }
        // Vault ACLs persist the canonical account subject as (user, UUID).
        Relation::morphMap(['user' => User::class]);
        $this->app['queue']->addConnector('files-sheets-recovery', fn () => new Ai\SheetsRecoveryConnector($this->app['db']));
        $this->app['router']->post(trim(config('vaulter-ai.route_prefix'), '/').'/runs', Ai\OfficeRunHttpController::class)
            ->middleware(config('vaulter-ai.middleware'))->name('files.vaulter-ai.runs.dispatch');
        Queue::createPayloadUsing(VaulterQueueHandler::payload(...));
        Queue::createPayloadUsing(Ai\SatelliteQueueHandler::payload(...));
        $this->app->booted(function (): void {
            foreach ($this->app['router']->getRoutes() as $route) {
                if ($route->named('vaulter.v1.collaboration.hub.*', 'vaulter.sheets.realtime.owner.call')) {
                    $route->middleware(Gating\RoomTenantMiddleware::class);

                    continue;
                }
                if ($route->named('vaulter-ai.workspace.runs.resume')) {
                    $route->middleware(Ai\OfficeRunHttpController::class);
                }
                $feature = match (true) {
                    $route->named('vaulter.v1.review.*', 'vaulter.v1.exchange.*') => 'vaulter.editor_pro.review',
                    $route->named('vaulter.sheets.v1.*', 'vaulter.sheets.realtime.session', 'vaulter.sheets.realtime.profile') => 'vaulter.sheets.realtime',
                    $route->named('vaulter.v1.documents.collaboration.session') => 'vaulter.collab.realtime,vaulter.sheets.realtime',
                    default => null,
                };
                if ($feature !== null) {
                    $route->middleware(Gating\RequireTenantVaulterFeatureMiddleware::class.':'.$feature);
                }
            }
        });
        $this->app->make(RetentionReaderRegistrar::class)->register(
            id: 'files.retention.attachment-holds',
            readerClass: AttachmentRetentionHoldReader::class,
            factory: fn () => $this->app->make(AttachmentRetentionHoldReader::class),
        );
        $this->app->make(LifecycleRegistrar::class)->register(model: File::class, policy: FileRetentionPolicy::class);
        $this->app->make(TenantSqlCarrierPolicies::class)->rule(new FilesVaulterCarrierRule);
        // All receipt issuers, including files.downloads.authorize, pass this owner boundary.
        DownloadReceipt::creating(static function (DownloadReceipt $receipt): void {
            $file = File::query()->find($receipt->file_version_id);
            if ($file === null) {
                throw new DownloadDenied('missing_bytes');
            }
            ServeReceipt::requireClean($file, $receipt->scope_type, $receipt->scope_id);
        });
        $this->app->make(TenantSqlOwnerExemptions::class)->register(exemption: new FilesTenantSqlExemption);
        if ($this->app->runningInConsole()) {
            $this->app->make(TenantSqlOwnerExemptions::class)->register(exemption: new class extends OwnerFrameSqlExemption
            {
                protected function selectFramePrefixes(): array
                {
                    return [VerifyFileRecovery::class];
                }

                public function bypassesSelect(string $table, array $frames): bool
                {
                    return $table === 'att_files' && parent::bypassesSelect($table, array_filter(
                        $frames,
                        static fn (array $frame): bool => ($frame['function'] ?? null) === 'schoolIds',
                    ));
                }
            });
            $this->commands([VerifyRecoveryCommand::class]);
        }
        $this->app['events']->listen(ConnectionEstablished::class, RegisterFileSqlGuard::class);

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'att_files', handler: FileErasureHandler::class, models: [File::class]);
        $modulePath = dirname(__DIR__, 3);

        $this->loadMigrationsFrom($modulePath.'/database/migrations');
        $this->loadRoutesFrom($modulePath.'/routes.php');
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        $candidate = dirname(base_path(), 2).'/contracts';
        if (is_dir($candidate.'/_shared')) {
            return $candidate;
        }

        return dirname(__DIR__, 6).'/contracts';
    }

    /** Foreign consumer ports default to named CapabilityUnavailable adapters until their owning protocol is configured. */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(DataLifecycleRegistry::class, LocalDataLifecycleRegistry::class);
        $this->app->bindIf(ExactVersionBindingPort::class, UnavailableExactVersionBinding::class);
        $this->app->scoped(BindExactVersionFile::class, BindExactVersionFile::class);
        $this->app->scoped(ReconcileExactVersionReceipt::class, ReconcileExactVersionReceipt::class);
    }
}

/** Registers the Files-owned verb so Vaulter can read the stored activity through its normal feed. */
final class FilesDocumentActivityPlugin implements ExtensionPlugin, WithModuleRuntime
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'edufy.files-document-activity', requires: ['vaulter.drive']);
    }

    public function register(PluginRegistrar $registrar): void {}

    public function moduleRuntime(): PluginModuleSpec
    {
        return new PluginModuleSpec(plugin: self::class, events: [FilesDocumentActivity::class]);
    }
}
