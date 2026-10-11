<?php

declare(strict_types=1);

namespace Files\Infrastructure\Erasure;

use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Capabilities;
use Files\Application\Binding\BindingLocks;
use Files\Application\Ports\Platform\DataLifecycleRegistry;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileRetentionLock;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final readonly class FileErasureHandler implements ErasureHandler
{
    private DataLifecycleRegistry $registry;

    private FileRetentionLock $lock;

    private Factory $storage;

    public function __construct(private Capabilities $manifest)
    {
        $this->manifest->requireCapability('files.erasure.coordinator');
        $this->registry = app(DataLifecycleRegistry::class);
        $this->lock = app(FileRetentionLock::class);
        $this->storage = app(Factory::class);
    }

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        $this->manifest->requireCapability('files.erasure.coordinator');

        $counts = ['tombstoned' => 0, 'retained' => 0];
        $this->registry->forEachContext(operation: function () use ($subjectUserId, $deadline, &$counts): void {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }
            $at = now();
            $unpurged = File::query()->where('uploaded_by', $subjectUserId)->whereNull('bytes_purged_at');
            $reasonOpen = (clone $unpurged)->whereNull('retention_hold_reason');
            $reasonOther = (clone $unpurged)->whereNotIn('retention_hold_reason', ['academic_archive', 'legal_hold']);
            $eligibleIds = array_values(array_unique([
                ...ModelSnapshot::stringList((clone $reasonOpen)->whereNull('retention_hold_until')->pluck('id')->all()),
                ...ModelSnapshot::stringList((clone $reasonOpen)->where('retention_hold_until', '<=', $at)->pluck('id')->all()),
                ...ModelSnapshot::stringList((clone $reasonOther)->whereNull('retention_hold_until')->pluck('id')->all()),
                ...ModelSnapshot::stringList((clone $reasonOther)->where('retention_hold_until', '<=', $at)->pluck('id')->all()),
            ]));
            $counts['retained'] += $unpurged->count() - count($eligibleIds);
            $eligible = File::query()->whereIn('id', $eligibleIds)->orderBy('id');
            /** @var File $candidate */
            foreach ($eligible->lazyById(chunkSize: 100) as $candidate) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    throw new LogicException('Erasure time budget exhausted; retry.');
                }
                $result = $this->lock->duringPurge(id: $candidate->id, operation: function () use ($candidate, &$counts): void {
                    $file = DB::transaction(callback: function () use ($candidate, &$counts): ?File {
                        BindingLocks::acquire([$candidate->id]);
                        /** @var File $file */
                        $file = File::query()->findOrFail($candidate->id);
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
