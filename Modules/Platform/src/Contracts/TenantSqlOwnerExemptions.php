<?php

declare(strict_types=1);

namespace Platform\Contracts;

/** Registration port for narrow SQL-guard exemptions. Owners do not see the guard. */
interface TenantSqlOwnerExemptions
{
    public function register(TenantSqlOwnerExemption $exemption): void;
}
