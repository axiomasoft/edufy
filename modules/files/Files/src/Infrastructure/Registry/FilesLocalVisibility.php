<?php

declare(strict_types=1);

namespace Files\Infrastructure\Registry;

use Files\Contracts\AttachableVisibility;
use Files\Contracts\FileData;

/** Files-owned visibility used by local detectors. It does not authorize a download. */
final class FilesLocalVisibility implements AttachableVisibility
{
    public function canView(FileData $file, string $actorId): bool
    {
        return false;
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        return false;
    }
}
