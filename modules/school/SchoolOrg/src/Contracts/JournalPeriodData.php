<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

final readonly class JournalPeriodData
{
    public function __construct(
        public string $startsOn,
        public string $endsOn,
    ) {}
}
