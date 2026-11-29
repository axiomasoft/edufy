<?php

declare(strict_types=1);

namespace Files\Application\Recovery;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Contracts\ReadableFileBytes;
use Files\Domain\Models\File;
use Files\Infrastructure\Storage\FilesDisk;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final readonly class VerifyFileRecovery
{
    public function __construct(
        private ReadableFileBytes $bytes,
        private TenantContext $tenant,
    ) {}

    /**
     * @return array{checked: int, ok: int, missing_bytes: list<string>, sha256_mismatch: list<string>,
     *     size_mismatch: list<string>, gc_window_valid: bool, pitr_window_hours: int,
     *     gc_retention_hours: int, orphan_count: int}
     */
    public function verify(?CarbonImmutable $at = null): array
    {
        $pitrHours = (int) config('files.storage.pitr_window_hours', 168);
        $marginHours = (int) config('files.storage.gc_safety_margin_hours', 48);
        $gcRetentionHours = (int) config('files.storage.gc_retention_hours', 240);
        $orphanCutoff = ($at ?? CarbonImmutable::now('UTC'))->subHours($gcRetentionHours);
        $report = [
            'checked' => 0,
            'ok' => 0,
            'missing_bytes' => [],
            'sha256_mismatch' => [],
            'size_mismatch' => [],
            'gc_window_valid' => $pitrHours >= 0 && $marginHours >= 48 && $gcRetentionHours > $pitrHours + max(48, $marginHours),
            'pitr_window_hours' => $pitrHours,
            'gc_retention_hours' => $gcRetentionHours,
            'orphan_count' => 0,
        ];

        $canonicalDisk = $this->bytes instanceof FilesDisk ? $this->bytes->diskName() : FilesDisk::CANONICAL_DISK;
        $verifyScope = function () use (&$report, $orphanCutoff, $canonicalDisk): void {
            foreach (File::query()->whereNull('bytes_purged_at')->orderBy('id')->lazyById(200) as $file) {
                $report['checked']++;
                $disk = $file->disk === $canonicalDisk || $file->disk === FilesDisk::CANONICAL_DISK
                    ? $this->bytes
                    : $this->legacyDisk($file->disk);
                if (! $disk->exists($file->storage_key)) {
                    $report['missing_bytes'][] = $file->id;

                    continue;
                }

                $stream = $disk->readStream($file->storage_key);
                if (! is_resource($stream)) {
                    throw new RuntimeException('Cannot open byte stream for file '.$file->id.'.');
                }
                try {
                    $context = hash_init('sha256');
                    $size = hash_update_stream($context, $stream);
                    if (! feof($stream)) {
                        throw new RuntimeException('Cannot read complete bytes for file '.$file->id.'.');
                    }
                    $sha256 = hash_final($context);
                } finally {
                    fclose($stream);
                }

                $sizeMatches = $size === $file->size_bytes;
                $sha256Matches = hash_equals($sha256, strtolower((string) $file->sha256));
                if (! $sizeMatches) {
                    $report['size_mismatch'][] = $file->id;
                }
                if (! $sha256Matches) {
                    $report['sha256_mismatch'][] = $file->id;
                }
                if ($sizeMatches && $sha256Matches) {
                    $report['ok']++;
                }
            }

            $report['orphan_count'] += File::query()
                ->whereNull('attachable_type')
                ->whereNull('attachable_id')
                ->where('created_at', '<', $orphanCutoff)
                ->count();
        };

        $this->tenant->runFor(TenantKey::platform(), $verifyScope);
        foreach ($this->schoolIds() as $schoolId) {
            $this->tenant->runFor(new TenantKey('school', $schoolId), $verifyScope);
        }

        return $report;
    }

    private function legacyDisk(string $name): Filesystem
    {
        $config = config("filesystems.disks.{$name}", []);
        if (($config['driver'] ?? null) === 'local') {
            return Storage::build([...$config, 'lazy_root_creation' => true]);
        }

        return Storage::disk($name);
    }

    /** @return iterable<string> */
    private function schoolIds(): iterable
    {
        foreach (DB::table('att_files')->select('school_id')->distinct()
            ->whereNotNull('school_id')->lazyById(200, 'school_id') as $row) {
            yield $row->school_id;
        }
    }
}
