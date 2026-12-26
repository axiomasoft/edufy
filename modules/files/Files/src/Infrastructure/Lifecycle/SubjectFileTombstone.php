<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Edufy\Kernel\Lifecycle\ErasureReport;
use Files\Contracts\FileBytes;
use Files\Domain\Models\File;
use Files\Domain\Models\UploadIntent;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Files\Infrastructure\Vaulter\VaulterFileBytes;
use Files\Infrastructure\Vaulter\VaulterFileCustody;
use Illuminate\Support\Facades\DB;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Contracts\Cas\BlobPins;

/** The advisory retention lock spans legacy byte deletion and its acknowledgement. */
final readonly class SubjectFileTombstone
{
    public function __construct(
        private FileRetentionLock $lock,
        private FileBytes $bytes,
        private VaulterDatabase $database,
        private BlobPins $pins,
        private EdufyVaulterTenantResolver $tenants,
    ) {}

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $counts = ['tombstoned' => 0, 'retained' => 0];
        foreach (File::query()->where('uploaded_by', $subjectUserId)->lazyById(100) as $candidate) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }
            $result = $this->lock->duringPurge($candidate->id, fn () => $this->eraseLocked($candidate));
            if ($result === 'busy') {
                throw new LogicException('Attachment lifecycle operation is busy; retry erasure.');
            }
            $counts[$result]++;
        }

        return new ErasureReport(action: 'tombstone', counts: $counts, retentionBasis: $counts['retained'] > 0 ? 'DP-08 §2.2: удержание на время разбирательства, правовое удержание или учебный архив.' : null);
    }

    private function eraseLocked(File $candidate): string
    {
        $mark = function () use ($candidate): File|string {
            $file = File::query()->lockForUpdate()->findOrFail($candidate->id);
            if ($file->bytes_purged_at !== null) {
                return 'tombstoned';
            }
            if ($file->retention_hold_reason !== null && ! in_array($file->retention_hold_reason, ['investigation', 'academic_archive', 'legal_hold'], true)) {
                throw new LogicException('Unknown attachment retention hold; owner policy verification required.');
            }
            if (in_array($file->retention_hold_reason, ['academic_archive', 'legal_hold'], true) || $file->retention_hold_until?->isFuture()) {
                return 'retained';
            }
            $file->forceFill([
                'expires_at' => $file->expires_at?->isPast() ? $file->expires_at : now()->subSecond(),
                'original_name' => '',
            ]);
            if ($file->vaulter_blob_id !== null) {
                $file->forceFill(['bytes_purged_at' => now()])->save();
                $this->pins->unpin($file->vaulter_blob_id, VaulterFileCustody::PIN_OWNER, $file->id);

                return 'tombstoned';
            }
            $file->save();

            return $file;
        };
        if ($candidate->vaulter_blob_id !== null) {
            if ($this->database->connection() !== DB::connection()) {
                throw new LogicException('Erasure requires the Files owner connection.');
            }

            return $this->tenants->forIntent(UploadIntent::query()->findOrFail($candidate->id), fn () => $this->database->transaction($mark));
        }
        $file = DB::transaction($mark);
        if (is_string($file)) {
            return $file;
        }
        $legacy = $this->bytes instanceof VaulterFileBytes ? $this->bytes->legacyDisk($file->disk) : $this->bytes;
        $legacy->delete($file->storage_key);
        File::query()->whereKey($file->id)->update(['bytes_purged_at' => now()]);

        return 'tombstoned';
    }
}
