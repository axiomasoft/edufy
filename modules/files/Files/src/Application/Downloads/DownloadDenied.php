<?php

declare(strict_types=1);

namespace Files\Application\Downloads;

use RuntimeException;

final class DownloadDenied extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
