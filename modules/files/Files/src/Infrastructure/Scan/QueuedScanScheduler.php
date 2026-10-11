<?php

declare(strict_types=1);

namespace Files\Infrastructure\Scan;

use Files\Contracts\ScanScheduler;

final readonly class QueuedScanScheduler implements ScanScheduler
{
    public function schedule(string $fileVersionId, ?string $schoolId): void
    {
        ScanFileVersionJob::dispatch($fileVersionId, $schoolId);
    }
}
