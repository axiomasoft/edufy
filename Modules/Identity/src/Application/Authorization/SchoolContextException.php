<?php

declare(strict_types=1);

namespace Identity\Application\Authorization;

use DomainException;

final class SchoolContextException extends DomainException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
