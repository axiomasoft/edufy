<?php

declare(strict_types=1);

namespace Files\Application\Scans;

use Files\Application\Binding\BindingLocks;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Files\Domain\Models\ScanVerdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Append-only scan verdicts. Pending is not a verdict and is never stored as clean. */
final readonly class ScanRecords
{
    public function current(string $fileVersionId): ?ScanVerdict
    {
        $row = ScanVerdict::query()->where('file_version_id', $fileVersionId)->orderByDesc('revision')->orderByDesc('id')->first();

        return $row instanceof ScanVerdict ? $row : null;
    }

    public function isCurrentClean(string $fileVersionId): bool
    {
        $row = $this->current($fileVersionId);

        return $row !== null && $row->verdict === ScanStatus::Clean->value;
    }

    public function record(string $fileVersionId, ScanStatus $verdict): int
    {
        if ($verdict === ScanStatus::Pending) {
            throw new LogicException('A pending scan is not a verdict.');
        }

        return DB::transaction(function () use ($fileVersionId, $verdict): int {
            BindingLocks::acquire([$fileVersionId]);
            $file = File::query()->find($fileVersionId);
            if (! $file instanceof File) {
                throw new LogicException('File version is missing.');
            }
            $next = ((int) $file->scan_revision) + 1;
            $row = new ScanVerdict;
            $row->forceFill([
                'id' => (string) Str::uuid7(),
                'file_version_id' => $file->id,
                'revision' => $next,
                'verdict' => $verdict->value,
                'created_at' => now(),
            ])->save();
            $file->forceFill([
                'scan_status' => $verdict,
                'scan_revision' => $next,
            ])->save();

            return $next;
        });
    }
}
