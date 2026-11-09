<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/AccountReader (owner: identity); owner protocol integration pending. */
interface AccountReader
{
    public function exists(string $userId): bool;

    public function isPlatformAdministrator(string $userId): bool;
}
