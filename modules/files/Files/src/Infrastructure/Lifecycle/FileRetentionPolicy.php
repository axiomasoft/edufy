<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Capabilities;
use Files\Application\Ports\Platform\RetentionDays;
use Files\Domain\Models\File;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class FileRetentionPolicy implements RetentionPolicy
{
    private RetentionDays $retention;

    private TenantContext $tenant;

    private Factory $storage;

    private FileRetentionLock $lock;

    public function __construct(private Capabilities $manifest)
    {
        $this->manifest->requireCapability('files.retention.settings');
        $this->retention = app(RetentionDays::class);
        $this->tenant = app(TenantContext::class);
        $this->storage = app(Factory::class);
        $this->lock = app(FileRetentionLock::class);
    }

    public function model(): string
    {
        return File::class;
    }

    public function mechanism(): string
    {
        return 'tombstone';
    }

    public function settingKey(): string
    {
        return 'privacy.att_retention_days';
    }

    public function guards(): array
    {
        return ['retention_hold_until', 'investigation', 'academic_archive', 'legal_hold'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        $this->manifest->requireCapability('files.retention.settings');

        $result = new RetentionResult;
        // The runner enters every school explicitly; platform rows have a separate null-school scope.
        if ($this->tenant->isPlatform()) {
            foreach ($this->schoolIds() as $schoolId) {
                /** @var RetentionResult $schoolResult */
                $schoolResult = $this->tenant->runFor(new TenantKey('school', $schoolId), fn () => $this->purge(at: $at));
                $result->candidates += $schoolResult->candidates;
                $result->purged += $schoolResult->purged;
                foreach ($schoolResult->skipped as $reason => $count) {
                    $result->skipped[$reason] = ($result->skipped[$reason] ?? 0) + $count;
                }
            }
        }
        $days = DB::transaction(callback: fn () => $this->retention->days(key: $this->settingKey()));
        foreach (File::query()->where('created_at', '<', $at->subDays($days))->whereNull('bytes_purged_at')->orderBy('id')->lazyById(500) as $candidate) {
            /** @var File $candidate */
            $this->purgeFile(candidate: $candidate, at: $at, result: $result);
        }

        return $result;
    }

    /** @return \Generator<int,string> */
    private function schoolIds(): \Generator
    {
        foreach (DB::cursor(query: 'SELECT DISTINCT school_id FROM att_files WHERE school_id IS NOT NULL ORDER BY school_id') as $row) {
            /** @var object{school_id:string} $row */
            yield $row->school_id;
        }
    }

    private function purgeFile(File $candidate, CarbonImmutable $at, RetentionResult $result): void
    {
        $reason = $this->lock->duringPurge(id: $candidate->id, operation: function () use ($candidate, $at, $result): ?string {
            return $this->retention->during(key: $this->settingKey(), operation: function (int $days) use ($candidate, $at, $result): ?string {
                $file = DB::transaction(callback: function () use ($candidate, $at, $result, $days): File|string|null {
                    /** @var File|null $file */
                    $file = File::query()->lockForUpdate()->find($candidate->id);
                    if ($file === null || $file->bytes_purged_at !== null) {
                        return null;
                    }
                    // Re-read the current policy under retained settings locks, including retries.
                    if ($file->created_at >= $at->subDays($days)) {
                        return 'retention';
                    }
                    $result->candidates++;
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
                    return $file;
                }
                $disk = $this->storage->disk($file->disk);
                if ($disk->exists($file->storage_key) && ! $disk->delete($file->storage_key) || $disk->exists($file->storage_key)) {
                    throw new RuntimeException('Provider failed to delete expired attachment bytes.');
                }
                DB::transaction(callback: function () use ($file, $at): void {
                    File::query()->whereKey($file->id)->update(['bytes_purged_at' => $at]);
                });
                $result->purged++;

                return null;
            });
        });
        if ($reason === 'busy') {
            $result->candidates++;
        }
        if ($reason !== null && $reason !== 'retention') {
            $result->skip(reason: $reason);
        }
    }
}
