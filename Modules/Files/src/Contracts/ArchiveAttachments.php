<?php

declare(strict_types=1);

namespace Files\Contracts;

interface ArchiveAttachments
{
    public function archive(string $attachableType, string $attachableId): void;

    public function archiveFileIfArchived(string $attachableType, string $attachableId, string $fileId): bool;
}
