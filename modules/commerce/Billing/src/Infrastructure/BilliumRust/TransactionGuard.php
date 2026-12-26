<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;

/** S04 Tx0 guard ensuring provider and Billium-Rust egress never runs inside a DB transaction. */
final class TransactionGuard
{
    public static function assertTx0(string $message = 'Provider egress requires Tx0'): void
    {
        if (DB::getFacadeRoot() === null) {
            return;
        }
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() !== 0
                || ($connection->getRawPdo() instanceof PDO && $connection->getRawPdo()->inTransaction())) {
                throw new LogicException($message);
            }
        }
    }
}
