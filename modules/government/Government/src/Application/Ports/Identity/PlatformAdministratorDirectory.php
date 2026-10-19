<?php

declare(strict_types=1);

namespace Government\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/PlatformAdministratorDirectory (owner: identity); calls stay within the identity owner boundary. */
interface PlatformAdministratorDirectory
{
    /** @return list<string> */
    public function administratorIds(): array;
}
