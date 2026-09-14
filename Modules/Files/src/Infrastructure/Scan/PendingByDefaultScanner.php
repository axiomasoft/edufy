<?php

declare(strict_types=1);

namespace Files\Infrastructure\Scan;

use Files\Contracts\AntivirusScanner;
use Files\Domain\Enums\ScanStatus;
use Files\Domain\Models\File;

final readonly class PendingByDefaultScanner implements AntivirusScanner
{
    public function scan(File $file): ScanStatus
    {
        $reason = config(key: 'edufy-files.scanner.skipped_reason');

        return is_string($reason) && $reason !== '' ? ScanStatus::Skipped : ScanStatus::Pending;
    }
}
