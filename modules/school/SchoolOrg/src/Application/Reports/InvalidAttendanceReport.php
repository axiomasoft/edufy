<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use InvalidArgumentException;

final class InvalidAttendanceReport extends InvalidArgumentException
{
    /** @var list<array{pointer: string, reason: string}> */
    public readonly array $violations;

    public readonly string $reason;

    /** @param list<array{pointer: string, reason: string}>|string $violations */
    public function __construct(array|string $violations)
    {
        if (is_string($violations)) {
            $this->reason = $violations;
            $this->violations = [['pointer' => '/', 'reason' => $violations]];
        } else {
            $this->violations = $violations;
            $this->reason = (string) ($violations[0]['reason'] ?? 'invalid_attendance_report');
        }

        parent::__construct('Invalid class term attendance draft.');
    }
}
