<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\ReleaseHold;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class ReleaseHoldAction implements ReleaseHold
{
    public function __construct(private FileRetentionLock $lock) {}

    public function release(string $fileId): File
    {
        return DB::transaction(callback: function () use ($fileId): File {
            DB::statement("SET LOCAL lock_timeout = '3s'");
            $this->lock->hold(id: $fileId);
            /** @var File $file */
            $file = File::query()->lockForUpdate()->findOrFail($fileId);
            if ($file->expires_at !== null) {
                throw new LogicException('A committed tombstone cannot be retained or resurrected.');
            }

            $file->forceFill(['retention_hold_until' => null, 'retention_hold_reason' => null])->save();

            return $file;
        });
    }
}
