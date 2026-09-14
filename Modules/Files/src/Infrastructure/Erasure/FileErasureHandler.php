<?php

declare(strict_types=1);

namespace Files\Infrastructure\Erasure;

use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\ErasureHandler;
use Platform\Contracts\ErasureReport;
use RuntimeException;

final readonly class FileErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry $registry, private FileRetentionLock $lock, private Factory $storage) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = ['tombstoned' => 0, 'retained' => 0];
        $this->registry->forEachContext(operation: function () use ($subjectUserId, $deadline, &$counts): void {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }
            $at = now();
            $unpurged = File::query()->where('uploaded_by', $subjectUserId)->whereNull('bytes_purged_at');
            $eligible = (clone $unpurged)
                ->whereRaw(sql: 'COALESCE(retention_hold_reason, ?) NOT IN (?, ?)', bindings: ['', 'academic_archive', 'legal_hold'])
                ->whereRaw(sql: 'COALESCE(retention_hold_until, ?::timestamptz) <= ?::timestamptz', bindings: [$at, $at]);
            $counts['retained'] += $unpurged->count() - (clone $eligible)->count();
            /** @var File $candidate */
            foreach ($eligible->lazyById(chunkSize: 100) as $candidate) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    throw new LogicException('Erasure time budget exhausted; retry.');
                }
                $result = $this->lock->duringPurge(id: $candidate->id, operation: function () use ($candidate, &$counts): void {
                    $file = DB::transaction(callback: function () use ($candidate, &$counts): ?File {
                        /** @var File $file */
                        $file = File::query()->lockForUpdate()->findOrFail($candidate->id);
                        if (in_array($file->retention_hold_reason, ['academic_archive', 'legal_hold'], true)
                            || $file->retention_hold_until !== null && $file->retention_hold_until->isFuture()) {
                            $counts['retained']++;

                            return null;
                        }
                        $file->forceFill(['expires_at' => $file->expires_at !== null && $file->expires_at->isPast() ? $file->expires_at : now()->subSecond(), 'original_name' => ''])->save();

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

                });
                if ($result === 'busy') {
                    throw new LogicException('Attachment lifecycle operation is busy; retry erasure.');
                }
            }
            $counts['tombstoned'] += File::query()->where('uploaded_by', $subjectUserId)->whereNotNull('bytes_purged_at')->count();
        });

        return new ErasureReport(action: 'tombstone', counts: $counts, retentionBasis: $counts['retained'] > 0 ? 'DP-08 §2.2: удержание на время разбирательства, правовое удержание или учебный архив.' : null);
    }
}
