<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Identity;

/** Identity consumer port (owning protocol unavailable): birth date of an account for the messenger age gate (replaces a direct Identity User query) */
interface AccountFacts
{
    public function birthDate(string $userId): ?string;
}
