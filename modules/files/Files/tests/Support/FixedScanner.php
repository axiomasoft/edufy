<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use Files\Contracts\AntivirusScanner;
use Files\Contracts\FileData;
use Files\Contracts\ScanStatus;

final class FixedScanner implements AntivirusScanner
{
    public function __construct(private readonly ScanStatus $status) {}

    public function scan(FileData $file): ScanStatus
    {
        return $this->status;
    }
}
