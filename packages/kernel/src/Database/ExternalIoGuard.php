<?php

declare(strict_types=1);

namespace Edufy\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * Enforces S04: external I/O must never run inside an open database transaction.
 */
final class ExternalIoGuard
{
    /** @param iterable<ConnectionInterface> $connections */
    public static function assertOutsideTransaction(iterable $connections, string $sinkName): void
    {
        foreach ($connections as $connection) {
            if ($connection->transactionLevel() > 0) {
                throw new RuntimeException(sprintf(
                    'External I/O to "%s" is forbidden inside an open database transaction (level %d; S04).',
                    $sinkName,
                    $connection->transactionLevel(),
                ));
            }
        }
    }
}
