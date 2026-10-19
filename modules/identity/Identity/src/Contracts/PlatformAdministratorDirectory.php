<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface PlatformAdministratorDirectory
{
    /** @return list<string> */
    public function administratorIds(): array;
}
