<?php

declare(strict_types=1);

namespace Social\Infrastructure\SocKit;

use Illuminate\Support\Facades\DB;
use LogicException;

final class SocKitWireBoundary
{
    public static function outsideTransaction(): void
    {
        foreach (DB::getConnections() as $connection) {
            if ($connection->transactionLevel() > 0) {
                throw new LogicException('Social owner calls require a transaction-free context.');
            }
        }
    }
}
