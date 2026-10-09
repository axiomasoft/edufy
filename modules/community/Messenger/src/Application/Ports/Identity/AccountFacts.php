<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Identity;

/** A2.5 consumer port (identity capability, pending:B2.1): birth date of an account for the messenger age gate (replaces a direct Identity User query) */
interface AccountFacts
{
    public function birthDate(string $userId): ?string;
}
