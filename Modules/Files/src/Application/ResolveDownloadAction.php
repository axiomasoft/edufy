<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\AttachableRegistry;
use Files\Contracts\ResolveDownload;
use Files\Domain\Enums\ScanStatus;
use Files\Domain\Models\File;

final readonly class ResolveDownloadAction implements ResolveDownload
{
    public function __construct(private AttachableRegistry $registry) {}

    public function resolve(string $fileId, string $actorId): ?File
    {
        $file = File::query()->find($fileId);

        if ($file === null) {
            return null;
        }

        if ($file->expires_at !== null && $file->expires_at->isPast()) {
            return null;
        }

        if ($file->scan_status === ScanStatus::Infected) {
            return null;
        }

        if ($file->scan_status === ScanStatus::Pending) {
            return $file->uploaded_by === $actorId ? $file : null;
        }

        if ($file->attachable_type === null || $file->attachable_id === null || ! $this->registry->has($file->attachable_type)) {
            return null;
        }

        return $this->registry->visibilityFor($file->attachable_type)->canView(file: $file, actorId: $actorId) ? $file : null;
    }
}
