<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/StudentAgeReader (owner: identity); owner protocol integration pending. */
interface StudentAgeReader
{
    /** null means that age cannot be established safely. */
    public function isMinor(string $studentId): ?bool;

    public function ageBand(string $userId): AgeBand;

    /** Whole years at today's date; null when birth date is unknown. */
    public function ageYears(string $userId): ?int;
}
