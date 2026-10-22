<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/StudentAgeReader (owner: identity); owning Identity protocol pending. */
interface StudentAgeReader
{
    /** null means that age cannot be established safely. */
    public function isMinor(string $studentId): ?bool;
}
