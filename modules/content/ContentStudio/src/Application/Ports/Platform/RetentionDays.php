<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/RetentionDays (owner: platform); disposition pending:B4.2 (A2.5). */
interface RetentionDays
{
    public function days(string $key): int;

    /** @template T
     * @param callable(int):T $operation
     * @return T */
    public function during(string $key, callable $operation): mixed;
}
