<?php

declare(strict_types=1);

namespace Files\Application\Prepare;

use RuntimeException;

final class PrepareRejected extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
