<?php

declare(strict_types=1);

namespace Government\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/PlatformAdministratorDirectory (owner: identity); disposition pending:B2.1 (A2.5). */
interface PlatformAdministratorDirectory
{
    /** @return list<string> */
    public function administratorIds(): array;
}
