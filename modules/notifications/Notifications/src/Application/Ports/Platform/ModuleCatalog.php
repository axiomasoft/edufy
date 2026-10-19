<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ModuleCatalog (owner: platform); availability follows the configured owner protocol. */
interface ModuleCatalog
{
    /** @return list<array{name: string, module_short: string, namespace: string, path: string}> */
    public function modules(): array;
}
