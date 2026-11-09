<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface StudentAgeReader
{
    /** null means that age cannot be established safely. */
    public function isMinor(string $studentId): ?bool;

    public function ageBand(string $userId): AgeBand;

    /** Whole years at today's date; null when birth date is unknown. */
    public function ageYears(string $userId): ?int;
}
