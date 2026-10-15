<?php

declare(strict_types=1);

namespace Tutoring\Application\Ports\Identity;

/** C3.2: consumer port of owner identity (identity.account_reader.exists). No learning use case yet: unavailable adapter. */
interface AccountReader
{
    public function exists(string $accountId): bool;
}
