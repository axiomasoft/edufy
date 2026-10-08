<?php

declare(strict_types=1);

namespace App\Runtime\Auth;

interface PrincipalResolver
{
    public function resolve(): ?PrincipalUser;
}
