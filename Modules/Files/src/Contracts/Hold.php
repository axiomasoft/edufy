<?php

declare(strict_types=1);

namespace Files\Contracts;

use DateTimeInterface;

interface Hold
{
    public function hold(string $fileId, DateTimeInterface $until, string $reason): FileData;
}
