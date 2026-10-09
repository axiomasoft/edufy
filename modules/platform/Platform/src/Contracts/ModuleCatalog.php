<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface ModuleCatalog
{
    /** @return list<array{name: string, module_short: string, namespace: string, path: string}> */
    public function modules(): array;
}
