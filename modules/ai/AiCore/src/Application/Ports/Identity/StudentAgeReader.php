<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/StudentAgeReader (owner: identity); owner protocol integration pending. */
interface StudentAgeReader
{
    /** Whole years at today's date; null when birth date is unknown. */
    public function ageYears(string $userId): ?int;
}
