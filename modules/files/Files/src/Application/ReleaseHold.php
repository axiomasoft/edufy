<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\AttachableRegistry;
use Files\Contracts\FileData;
use Files\Contracts\ReleaseHold as ReleaseHoldContract;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class ReleaseHold implements ReleaseHoldContract
{
    public function __construct(private FileRetentionLock $lock, private AttachableRegistry $registry) {}

    public function release(string $fileId): FileData
    {
        return DB::transaction(callback: function () use ($fileId): FileData {
            DB::statement("SET LOCAL lock_timeout = '3s'");
            $this->lock->hold(id: $fileId);
            /** @var File $file */
            $file = File::query()->lockForUpdate()->findOrFail($fileId);
            if ($file->expires_at !== null) {
                throw new LogicException('A committed tombstone cannot be retained or resurrected.');
            }

            $archived = $file->attachable_type !== null && $file->attachable_id !== null
                && $this->registry->isArchived(attachableType: $file->attachable_type, attachableId: $file->attachable_id);
            // Releasing another hold cannot release the owner's still-active archive obligation.
            $file->forceFill([
                'retention_hold_until' => $archived ? $file->retention_hold_until : null,
                'retention_hold_reason' => $archived ? 'academic_archive' : null,
            ])->save();

            return $file->toData();
        });
    }
}
