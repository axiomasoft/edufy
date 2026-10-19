<?php

declare(strict_types=1);

namespace Timetable\Contracts;

use DateTimeInterface;

final readonly class SubstitutionInput
{
    public function __construct(
        public string $teacherId,
        public string $reason,
        public DateTimeInterface $validFrom,
        public ?DateTimeInterface $validTo,
    ) {}
}
