<?php

declare(strict_types=1);

namespace Files\Contracts;

interface ScanScheduler
{
    public function schedule(string $fileVersionId, ?string $schoolId): void;
}
