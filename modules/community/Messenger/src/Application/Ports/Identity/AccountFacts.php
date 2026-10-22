<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Identity;

/** Identity consumer port: age of an account in whole years for the messenger age gate (identity.principal.resolve, no birth date) */
interface AccountFacts
{
    public function ageYears(string $userId): ?int;
}
