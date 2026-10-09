<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Files;

/** Local consumer copy of Files/Contracts/ArchiveAttachments (owner: files); disposition pending:B3.1 (A2.5). */
interface ArchiveAttachments
{
    public function archive(string $attachableType, string $attachableId): void;

    /** Releases only expired archival holds; false preserves an independent legal/investigation hold. */
    public function releaseExpired(string $attachableType, string $attachableId): bool;

    public function archiveFileIfArchived(string $attachableType, string $attachableId, string $fileId): bool;
}
