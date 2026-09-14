<?php

declare(strict_types=1);

namespace Files\Contracts;

use Files\Domain\Enums\ScanStatus;
use Files\Domain\Models\File;

interface AntivirusScanner
{
    public function scan(File $file): ScanStatus;
}
