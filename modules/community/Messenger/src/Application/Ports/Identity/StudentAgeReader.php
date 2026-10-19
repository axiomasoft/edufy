<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/StudentAgeReader (owner: identity); owning identity protocol unavailable. */
interface StudentAgeReader
{
    /** null means that age cannot be established safely. */
    public function isMinor(string $studentId): ?bool;

    public function ageBand(string $userId): AgeBand;

    /** Whole years at today's date; null when birth date is unknown. */
    public function ageYears(string $userId): ?int;
}
