<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface AccountReader
{
    public function exists(string $userId): bool;

    public function isPlatformAdministrator(string $userId): bool;
}
