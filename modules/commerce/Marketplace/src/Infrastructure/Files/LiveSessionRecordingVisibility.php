<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Files;

use Marketplace\Application\Ports\Files\AttachableVisibility;
use Marketplace\Application\Ports\Files\FileData;

final readonly class LiveSessionRecordingVisibility implements AttachableVisibility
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
