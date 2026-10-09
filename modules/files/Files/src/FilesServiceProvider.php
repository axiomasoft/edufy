<?php

declare(strict_types=1);

namespace Files;

use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Runtime\ServiceCatalog;
use Files\Application\Ports\Platform\DataLifecycleRegistry;
use Files\Application\Ports\Platform\RetentionDays;
use Files\Contracts\AntivirusScanner;
use Files\Contracts\ArchiveAttachments;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachFile;
use Files\Contracts\AttachmentRetentionFacts;
use Files\Contracts\HasAttachment;
use Files\Contracts\Hold;
use Files\Contracts\PublishFile;
use Files\Contracts\ReleaseHold;
use Files\Contracts\ResolveDownload;
use Files\Contracts\UploadFile;
use Files\Domain\Models\File;
use Files\Infrastructure\Erasure\FileErasureHandler;
use Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader;
use Files\Infrastructure\Lifecycle\FileRetentionPolicy;
use Files\Infrastructure\Registry\AttachableRegistryImpl;
use Files\Infrastructure\Scan\PendingByDefaultScanner;
use Files\Infrastructure\Tenancy\FilesTenantSqlExemption;
use Files\Infrastructure\Unavailable\PlatformDataLifecycleRegistry;
use Files\Infrastructure\Unavailable\PlatformRetentionDays;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\ServiceProvider;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerUnavailableAdapters();
        $this->app->scoped(abstract: Contracts\ReplaceAttachments::class, concrete: Application\ReplaceAttachments::class);
        $this->app->singleton(abstract: AttachableRegistry::class, concrete: AttachableRegistryImpl::class);
        $this->app->bind(abstract: AntivirusScanner::class, concrete: PendingByDefaultScanner::class);
        $this->app->bind(abstract: UploadFile::class, concrete: Application\UploadFile::class);
        $this->app->bind(abstract: AttachFile::class, concrete: Application\AttachFile::class);
        $this->app->bind(abstract: ArchiveAttachments::class, concrete: Application\ArchiveAttachments::class);
        $this->app->bind(abstract: ResolveDownload::class, concrete: Application\ResolveDownload::class);
        $this->app->bind(abstract: PublishFile::class, concrete: Application\PublishFile::class);
        $this->app->bind(abstract: Hold::class, concrete: Application\Hold::class);
        $this->app->bind(abstract: ReleaseHold::class, concrete: Application\ReleaseHold::class);
        $this->app->bind(abstract: HasAttachment::class, concrete: Application\AttachFile::class);
        $this->app->scoped(abstract: AttachmentRetentionFacts::class, concrete: AttachmentRetentionHoldReader::class);
        $this->app->bind(abstract: Application\ResolveDownload::class, concrete: Application\ResolveDownload::class);
        $this->app->bind(abstract: Application\PublishFile::class, concrete: Application\PublishFile::class);
        $this->app->bind(abstract: FileRetentionPolicy::class, concrete: FileRetentionPolicy::class);
        $this->app->bind(abstract: FileErasureHandler::class, concrete: FileErasureHandler::class);
        foreach ([
            ResolveDownload::class => 'files.attachments.owner-contract',
            Application\ResolveDownload::class => 'files.attachments.owner-contract',
            PublishFile::class => 'files.attachments.owner-contract',
            Application\PublishFile::class => 'files.attachments.owner-contract',
            FileRetentionPolicy::class => 'files.retention.settings',
            FileErasureHandler::class => 'files.erasure.coordinator',
        ] as $abstract => $capability) {
            $this->app->beforeResolving($abstract, function () use ($capability): void {
                ServiceCatalog::requireCapability($capability);
            });
        }
    }

    public function boot(): void
    {
        $this->app->make(RetentionReaderRegistrar::class)->register(
            id: 'files.retention.attachment-holds',
            readerClass: AttachmentRetentionHoldReader::class,
            factory: fn () => $this->app->make(AttachmentRetentionHoldReader::class),
        );
        $this->app->make(LifecycleRegistrar::class)->register(model: File::class, policy: FileRetentionPolicy::class);
        $this->app->make(TenantSqlOwnerExemptions::class)->register(exemption: new FilesTenantSqlExemption);
        $this->app['events']->listen(ConnectionEstablished::class, Infrastructure\Composition\RegisterFileSqlGuard::class);

        $this->app->make(LifecycleRegistrar::class)->registerErasure(contour: 'att_files', handler: FileErasureHandler::class, models: [File::class]);
        $modulePath = dirname(__DIR__);

        $this->loadMigrationsFrom($modulePath.'/database/migrations');
    }

    /** A2.4: consumer ports of foreign capabilities -> named CapabilityUnavailable adapters (owner implementation pending). */
    private function registerUnavailableAdapters(): void
    {
        $this->app->bind(DataLifecycleRegistry::class, PlatformDataLifecycleRegistry::class);
        $this->app->bind(RetentionDays::class, PlatformRetentionDays::class);
    }
}
