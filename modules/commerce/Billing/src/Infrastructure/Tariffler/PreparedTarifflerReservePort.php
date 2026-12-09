<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Quotas\Data\ReservationReceipt;

interface PreparedTarifflerReservePort
{
    public function prepareReserve(CommandIdentity $identity, AccessQuery $query, string $meter, string $maximum): PreparedReserveCommand;

    public function executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt;
}
