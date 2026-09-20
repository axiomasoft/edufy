<?php

declare(strict_types=1);

namespace Files\Contracts;

interface AntivirusScanner
{
    public function scan(FileData $file): ScanStatus;
}
