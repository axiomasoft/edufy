<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Files;

use Files\Contracts\AttachableVisibility;
use Files\Contracts\FileData;

final readonly class ReportAttachmentVisibility implements AttachableVisibility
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
