<?php
namespace Files;
declare(ticks=1):
class FilesServiceProvider { public function boot() {
$this->app->make(\Edufy\Kernel\Lifecycle\RetentionReaderRegistrar::class)->register(
    id: 'files.retention.attachment-holds',
    readerClass: \Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class,
    factory: fn () => $this->app->make(\Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class),
);
} }
enddeclare;