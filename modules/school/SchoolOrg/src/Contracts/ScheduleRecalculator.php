<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ScheduleRecalculator
{
    public function recalculate(string $schoolId, string $from, string $to): void;
}
