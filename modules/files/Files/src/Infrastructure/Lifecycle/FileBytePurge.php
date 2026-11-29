<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Files\Contracts\FileBytes;
use Files\Domain\Models\File;
use Files\Infrastructure\Storage\FilesDisk;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** Deletes expired file bytes and keeps the tombstone row. A second pass does not delete again. */
final readonly class FileBytePurge
{
    public function __construct(
        private FileRetentionLock $lock,
        private FileBytes $bytes,
        private ?Factory $legacyStorage = null,
    ) {}

    public function purge(CarbonImmutable $at, int $days = 730): RetentionResult
    {
        $pitrHours = (int) config('files.storage.pitr_window_hours', 168);
        $marginHours = (int) config('files.storage.gc_safety_margin_hours', 48);
        $gcRetentionHours = (int) config('files.storage.gc_retention_hours', 240);
        $requiredMargin = max(48, $marginHours);
        if ($pitrHours < 0 || $marginHours < 48 || $gcRetentionHours <= $pitrHours + $requiredMargin) {
            throw new LogicException(sprintf(
                'Invalid files GC recovery window: gc_retention_hours (%d) must be strictly greater than pitr_window_hours (%d) + %d.',
                $gcRetentionHours,
                $pitrHours,
                $requiredMargin,
            ));
        }

        $requestedCutoff = $at->subDays($days);
        $gcCutoff = $at->subHours($gcRetentionHours);
        $effectiveCutoff = $requestedCutoff->lessThan($gcCutoff) ? $requestedCutoff : $gcCutoff;
        $result = new RetentionResult;
        foreach (File::query()->where('created_at', '<', $effectiveCutoff)->whereNull('bytes_purged_at')->orderBy('id')->lazyById(100) as $candidate) {
            /** @var File $candidate */
            $reason = $this->lock->duringPurge(id: $candidate->id, operation: function () use ($candidate, $at, $effectiveCutoff, $gcCutoff, $days, $result): ?string {
                $file = DB::transaction(function () use ($candidate, $at, $effectiveCutoff, $gcCutoff, $days, $result): File|string|null {
                    /** @var File|null $file */
                    $file = File::query()->lockForUpdate()->find($candidate->id);
                    if ($file === null || $file->bytes_purged_at !== null) {
                        return null;
                    }
                    if ($file->created_at >= $effectiveCutoff) {
                        return 'retention';
                    }
                    $result->candidates++;
                    if ($file->retention_hold_reason !== null && ! in_array($file->retention_hold_reason, ['investigation', 'academic_archive', 'legal_hold'], true)) {
                        return 'unknown_hold';
                    }
                    if (in_array($file->retention_hold_reason, ['academic_archive', 'legal_hold'], true)) {
                        return $file->retention_hold_reason;
                    }
                    if ($file->retention_hold_until !== null && $file->retention_hold_until > $at) {
                        return $file->retention_hold_reason ?? 'retention_hold_until';
                    }
                    if ($file->expires_at === null) {
                        $file->forceFill(['expires_at' => $file->created_at->addDays($days)])->save();
                    }
                    if ($file->expires_at >= $gcCutoff) {
                        return 'retention';
                    }

                    return $file;
                });
                if (! $file instanceof File) {
                    return is_string($file) ? $file : null;
                }
                $this->deleteBytes($file);
                DB::transaction(function () use ($file, $at): void {
                    File::query()->whereKey($file->id)->update(['bytes_purged_at' => $at]);
                });
                $result->purged++;

                return null;
            });
            if ($reason === 'busy') {
                $result->candidates++;
                $result->skip('busy');
            } elseif (is_string($reason) && $reason !== 'retention') {
                $result->skip($reason);
            }
        }

        return $result;
    }

    private function deleteBytes(File $file): void
    {
        $canonicalDisk = $this->bytes instanceof FilesDisk ? $this->bytes->diskName() : FilesDisk::CANONICAL_DISK;
        if ($file->disk === $canonicalDisk || $file->disk === FilesDisk::CANONICAL_DISK) {
            $this->bytes->delete($file->storage_key);
            if ($this->bytes->exists($file->storage_key)) {
                throw new RuntimeException('Canonical file byte store failed to delete expired attachment bytes.');
            }

            return;
        }

        if ($this->legacyStorage === null) {
            throw new RuntimeException("Unsupported non-canonical file disk: {$file->disk}");
        }
        $disk = $this->legacyStorage->disk($file->disk);
        if (($disk->exists($file->storage_key) && ! $disk->delete($file->storage_key)) || $disk->exists($file->storage_key)) {
            throw new RuntimeException('Provider failed to delete expired attachment bytes.');
        }
    }
}
