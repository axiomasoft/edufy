<?php

declare(strict_types=1);

namespace Files\Application\Uploads;

use RuntimeException;

/** Byte intake rejected. No file version is kept for mismatch or expiry. */
final class UploadRejected extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
