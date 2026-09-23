<?php

declare(strict_types=1);

namespace Files\Contracts;

interface ReleaseHold
{
    public function release(string $fileId): FileData;
}
