<?php

declare(strict_types=1);

namespace Contingent\Contracts;

use DomainException;

final class EnrollmentException extends DomainException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
