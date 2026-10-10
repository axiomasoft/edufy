<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use Files\Contracts\AntivirusScanner;
use Files\Contracts\FileData;
use Files\Contracts\ScanStatus;
use RuntimeException;

final class ThrowingScanner implements AntivirusScanner
{
    public function scan(FileData $file): ScanStatus
    {
        throw new RuntimeException('scanner down');
    }
}
