<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Files;

use Moderation\Application\Ports\Files\AttachableVisibility;
use Moderation\Application\Ports\Files\FileData;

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
