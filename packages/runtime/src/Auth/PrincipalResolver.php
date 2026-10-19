<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

interface PrincipalResolver
{
    public function resolve(): ?PrincipalUser;
}
