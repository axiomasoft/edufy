<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use InvalidArgumentException;

final class InvalidAttendanceReport extends InvalidArgumentException
{
    /** @param list<array{pointer: string, reason: string}> $violations */
    public function __construct(public readonly array $violations)
    {
        parent::__construct('Invalid class term attendance draft.');
    }
}
