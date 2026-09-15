<?php

declare(strict_types=1);

namespace Files;

use Files\Application\ArchiveAttachmentsAction;
use Files\Application\AttachFileAction;
use Files\Application\HoldAction;
use Files\Application\PublishFileAction;
use Files\Application\ReleaseHoldAction;
use Files\Application\ResolveDownloadAction;
use Files\Application\UploadFileAction;
use Files\Contracts\AntivirusScanner;
use Files\Contracts\ArchiveAttachments;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\AttachFile;
use Files\Contracts\HasAttachment;
use Files\Contracts\Hold;
use Files\Contracts\PublishFile;
use Files\Contracts\ReleaseHold;
use Files\Contracts\ResolveDownload;
use Files\Contracts\UploadFile;
use Files\Domain\Models\File;
use Files\Infrastructure\Erasure\FileErasureHandler;
use Files\Infrastructure\Lifecycle\FileRetentionPolicy;
use Files\Infrastructure\Lifecycle\FileRetentionSqlGuard;
use Files\Infrastructure\Registry\AttachableRegistryImpl;
use Files\Infrastructure\Scan\PendingByDefaultScanner;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\DataLifecycleRegistry;

// Contracts is the only public module surface. Actions are external entry points;
// Services are internal. Use the Action and Service suffixes respectively.
final class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(abstract: Contracts\ReplaceAttachments::class, concrete: Application\ReplaceAttachmentsAction::class);
        $this->app->singleton(abstract: AttachableRegistry::class, concrete: AttachableRegistryImpl::class);
        $this->app->bind(abstract: AntivirusScanner::class, concrete: PendingByDefaultScanner::class);
        $this->app->bind(abstract: UploadFile::class, concrete: UploadFileAction::class);
        $this->app->bind(abstract: AttachFile::class, concrete: AttachFileAction::class);
        $this->app->bind(abstract: ArchiveAttachments::class, concrete: ArchiveAttachmentsAction::class);
        $this->app->bind(abstract: ResolveDownload::class, concrete: ResolveDownloadAction::class);
        $this->app->bind(abstract: PublishFile::class, concrete: PublishFileAction::class);
        $this->app->bind(abstract: Hold::class, concrete: HoldAction::class);
        $this->app->bind(abstract: ReleaseHold::class, concrete: ReleaseHoldAction::class);
        $this->app->bind(abstract: HasAttachment::class, concrete: AttachFileAction::class);
    }

    public function boot(): void
    {
        $this->app->make(DataLifecycleRegistry::class)->register(model: File::class, policy: FileRetentionPolicy::class);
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
