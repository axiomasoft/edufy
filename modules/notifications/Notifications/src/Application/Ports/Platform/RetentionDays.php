<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/RetentionDays (owner: platform); availability follows the configured owner protocol. */
interface RetentionDays
{
    public function days(string $key): int;

    /** @template T
     * @param callable(int):T $operation
     * @return T */
    public function during(string $key, callable $operation): mixed;
}
