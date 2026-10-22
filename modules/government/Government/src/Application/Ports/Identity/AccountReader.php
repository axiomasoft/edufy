<?php

declare(strict_types=1);

namespace Government\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/AccountReader (owner: identity); calls stay within the identity owner boundary. */
interface AccountReader
{
    public function exists(string $userId): bool;

    public function isPlatformAdministrator(string $userId): bool;
}
