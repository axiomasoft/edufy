<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Files\ArchiveAttachments;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class FilesArchiveAttachments implements ArchiveAttachments
{
    public function archive(string $attachableType, string $attachableId, ?string $idempotencyKey = null): void
    {
        throw new CapabilityUnavailable('school.files.archive_attachments.archive', 'files', 'pending:school.files.archive_attachments.archive');
    }

    public function releaseExpired(string $attachableType, string $attachableId): bool
    {
        throw new CapabilityUnavailable('school.files.archive_attachments.releaseExpired', 'files', 'pending:school.files.archive_attachments.releaseExpired');
    }

    public function archiveFileIfArchived(string $attachableType, string $attachableId, string $fileId): bool
    {
        throw new CapabilityUnavailable('school.files.archive_attachments.archiveFileIfArchived', 'files', 'pending:school.files.archive_attachments.archiveFileIfArchived');
    }
}
