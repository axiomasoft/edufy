<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Edufy\Kernel\Lifecycle\ErasureReport;
use Files\Domain\Models\File;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** Owner tombstone of subject bytes. A replay does not call the provider again. */
final readonly class SubjectFileTombstone
{
    public function __construct(private FileRetentionLock $lock, private Factory $storage) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = ['tombstoned' => 0, 'retained' => 0];
        /** @var File $candidate */
        foreach (File::query()->where('uploaded_by', $subjectUserId)->orderBy('id')->lazyById(100) as $candidate) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }
            if ($candidate->bytes_purged_at !== null) {
                $counts['tombstoned']++;

                continue;
            }
            $result = $this->lock->duringPurge(id: $candidate->id, operation: function () use ($candidate, &$counts): void {
                $file = DB::transaction(function () use ($candidate, &$counts): ?File {
                    /** @var File $file */
                    $file = File::query()->findOrFail($candidate->id);
                    if ($file->bytes_purged_at !== null) {
                        $counts['tombstoned']++;

                        return null;
                    }
                    if ($file->retention_hold_reason !== null && ! in_array($file->retention_hold_reason, ['investigation', 'academic_archive', 'legal_hold'], true)) {
                        throw new LogicException('Unknown attachment retention hold; owner policy verification required.');
                    }
                    if (in_array($file->retention_hold_reason, ['academic_archive', 'legal_hold'], true) || ($file->retention_hold_until !== null && $file->retention_hold_until->isFuture())) {
                        $counts['retained']++;

                        return null;
                    }
                    $file->forceFill([
                        'expires_at' => $file->expires_at !== null && $file->expires_at->isPast() ? $file->expires_at : now()->subSecond(),
                        'original_name' => '',
                    ])->save();

                    return $file;
                });
                if ($file === null) {
                    return;
                }
                $disk = $this->storage->disk($file->disk);
                if (($disk->exists($file->storage_key) && ! $disk->delete($file->storage_key)) || $disk->exists($file->storage_key)) {
                    throw new RuntimeException('Erasure failed to delete attachment bytes.');
                }
                File::query()->whereKey($file->id)->update(['bytes_purged_at' => $file->bytes_purged_at ?? now()]);
                $counts['tombstoned']++;
            });
            if ($result === 'busy') {
                throw new LogicException('Attachment lifecycle operation is busy; retry erasure.');
            }
        }

        return new ErasureReport(action: 'tombstone', counts: $counts, retentionBasis: $counts['retained'] > 0 ? 'DP-08 §2.2: удержание на время разбирательства, правовое удержание или учебный архив.' : null);
    }
}
