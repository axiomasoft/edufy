<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Files\Domain\Models\File;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Deletes expired file bytes and keeps the tombstone row. A second pass does not delete again. */
final readonly class FileBytePurge
{
    public function __construct(private FileRetentionLock $lock, private Factory $storage) {}

    public function purge(CarbonImmutable $at, int $days = 730): RetentionResult
    {
        $result = new RetentionResult;
        foreach (File::query()->where('created_at', '<', $at->subDays($days))->whereNull('bytes_purged_at')->orderBy('id')->lazyById(100) as $candidate) {
            /** @var File $candidate */
            $reason = $this->lock->duringPurge(id: $candidate->id, operation: function () use ($candidate, $at, $days, $result): ?string {
                $file = DB::transaction(function () use ($candidate, $at, $days, $result): File|string|null {
                    /** @var File|null $file */
                    $file = File::query()->lockForUpdate()->find($candidate->id);
                    if ($file === null || $file->bytes_purged_at !== null) {
                        return null;
                    }
                    if ($file->created_at >= $at->subDays($days)) {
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
                        $file->forceFill(['expires_at' => $at])->save();
                    }

                    return $file;
                });
                if (! $file instanceof File) {
                    return is_string($file) ? $file : null;
                }
                $disk = $this->storage->disk($file->disk);
                if ($disk->exists($file->storage_key) && ! $disk->delete($file->storage_key) || $disk->exists($file->storage_key)) {
                    throw new RuntimeException('Provider failed to delete expired attachment bytes.');
                }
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
}
