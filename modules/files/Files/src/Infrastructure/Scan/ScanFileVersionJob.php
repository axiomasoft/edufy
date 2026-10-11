<?php

declare(strict_types=1);

namespace Files\Infrastructure\Scan;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Files\Application\Scans\ScanRecords;
use Files\Contracts\AntivirusScanner;
use Files\Contracts\ScanStatus;
use Files\Domain\Models\File;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Records a scan verdict. A missing or throwing scanner leaves the version pending and never writes clean. */
final class ScanFileVersionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $fileVersionId, public ?string $schoolId)
    {
        $this->onQueue('files');
    }

    public function handle(ScanRecords $records, TenantContext $tenant): void
    {
        $run = function () use ($records): void {
            $file = File::query()->find($this->fileVersionId);
            if (! $file instanceof File || $file->sha256 === null) {
                return;
            }
            if (! app()->bound(AntivirusScanner::class)) {
                return;
            }
            try {
                $verdict = app(AntivirusScanner::class)->scan($file->toData());
            } catch (Throwable) {
                return;
            }
            if ($verdict === ScanStatus::Pending) {
                return;
            }
            $records->record(fileVersionId: $file->id, verdict: $verdict);
        };
        try {
            if (is_string($this->schoolId) && $this->schoolId !== '') {
                $tenant->runFor(new TenantKey('school', $this->schoolId), $run);

                return;
            }
            $tenant->runFor(TenantKey::platform(), operation: $run);
        } catch (Throwable) {
            // Leave the stored status pending. Do not write clean.
        }
    }
}
