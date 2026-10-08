<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface BootstrapAdmin
{
    public function ensure(string $email, string $credential): string;
}
