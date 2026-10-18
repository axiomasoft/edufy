<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Files\ArchiveAttachments;

/** A2.5: files capability is not available in the school service until pending:B3.1; every call throws before any SQL/IO. */
final class FilesArchiveAttachments implements ArchiveAttachments
{
    public function archive(string $attachableType, string $attachableId): void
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
