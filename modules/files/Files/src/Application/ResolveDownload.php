<?php

declare(strict_types=1);

namespace Files\Application;

use App\Runtime\CompositionManifest;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\FileData;
use Files\Contracts\ResolveDownload as ResolveDownloadContract;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;

final readonly class ResolveDownload implements ResolveDownloadContract
{
    public function __construct(private AttachableRegistry $registry, private CompositionManifest $manifest)
    {
        $this->manifest->requireCapability('files.attachments.owner-contract');
    }

    public function resolve(string $fileId, string $actorId): ?FileData
    {
        $this->manifest->requireCapability('files.attachments.owner-contract');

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
            return $file->uploaded_by === $actorId ? $file->toData() : null;
        }

        if ($file->attachable_type === null || $file->attachable_id === null || ! $this->registry->has($file->attachable_type)) {
            return null;
        }

        $fact = $file->toData();

        return $this->registry->visibilityFor($file->attachable_type)->canView(file: $fact, actorId: $actorId) ? $fact : null;
    }
}
