<?php

declare(strict_types=1);

namespace AiCore\Application\Maintenance;

interface PartitionMaintenance
{
    /** @template T
     * @param  callable(): T  $operation
     * @return T
     */
    public function withMaintenanceLock(callable $operation): mixed;

    public function recoverPendingDetaches(): int;
}
