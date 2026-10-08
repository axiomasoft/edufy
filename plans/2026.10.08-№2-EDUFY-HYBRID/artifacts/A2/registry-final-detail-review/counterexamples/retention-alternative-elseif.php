<?php
namespace Files;
class FilesServiceProvider { public function boot() {
if (true): null; elseif (false): null;
$this->app->make(\Edufy\Kernel\Lifecycle\RetentionReaderRegistrar::class)->register(
    id: 'files.retention.attachment-holds',
    readerClass: \Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class,
    factory: fn () => $this->app->make(\Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader::class),
);
endif;
} }
