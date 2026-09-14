<?php

declare(strict_types=1);

namespace Files\Contracts;

use DateTimeInterface;
use Files\Domain\Models\File;

interface Hold
{
    public function hold(string $fileId, DateTimeInterface $until, string $reason): File;
}
