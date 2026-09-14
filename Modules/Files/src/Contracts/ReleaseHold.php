<?php

declare(strict_types=1);

namespace Files\Contracts;

use Files\Domain\Models\File;

interface ReleaseHold
{
    public function release(string $fileId): File;
}
