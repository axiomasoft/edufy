<?php

declare(strict_types=1);

namespace Files;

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
use Files\Infrastructure\Lifecycle\FileRetentionSqlGuard;
use Files\Infrastructure\Registry\AttachableRegistryImpl;
use Files\Infrastructure\Scan\PendingByDefaultScanner;
use Files\Infrastructure\Tenancy\FilesTenantSqlExemption;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\RetentionHoldFacts;
use Platform\Contracts\TenantSqlOwnerExemptions;

// Contracts is the only public module surface. Neighbor modules depend on Contracts,
// not this module's Application. Operations are verb+object without an Action suffix; Services stay internal.
final class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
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
    }

    public function boot(): void
    {
        $this->app->make(RetentionHoldFacts::class)->register($this->app->make(AttachmentRetentionHoldReader::class));
        $this->app->make(DataLifecycleRegistry::class)->register(model: File::class, policy: FileRetentionPolicy::class);
        $this->app->make(TenantSqlOwnerExemptions::class)->register(exemption: new FilesTenantSqlExemption);
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $event->connection->beforeExecuting(function (string $sql): void {
                $this->app->make(FileRetentionSqlGuard::class)->check(sql: $sql);
            });
        });

        $this->app->make(DataLifecycleRegistry::class)->registerErasure(contour: 'att_files', handler: FileErasureHandler::class, models: [File::class]);
        $modulePath = dirname(__DIR__);

        if (is_file($modulePath.'/routes.php')) {
            $this->loadRoutesFrom($modulePath.'/routes.php');
        }

        if (is_dir($modulePath.'/database/migrations')) {
            $this->loadMigrationsFrom($modulePath.'/database/migrations');
        }
    }
}
