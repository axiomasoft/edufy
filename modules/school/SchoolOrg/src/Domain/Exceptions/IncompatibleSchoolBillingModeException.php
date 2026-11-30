<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Exceptions;

use DomainException;
use SchoolOrg\Domain\Enums\SchoolBillingMode;
use SchoolOrg\Domain\Enums\SchoolOwnershipKind;

final class IncompatibleSchoolBillingModeException extends DomainException
{
    public function __construct(SchoolOwnershipKind $kind, SchoolBillingMode $mode)
    {
        parent::__construct("School ownership {$kind->value} does not allow billing mode {$mode->value}.");
    }
}
