<?php

declare(strict_types=1);

namespace Files\Contracts;

interface ArchiveAttachments
{
    public function archive(string $attachableType, string $attachableId): void;

    /** Releases only expired archival holds; false preserves an independent legal/investigation hold. */
    public function releaseExpired(string $attachableType, string $attachableId): bool;

    public function archiveFileIfArchived(string $attachableType, string $attachableId, string $fileId): bool;
}
