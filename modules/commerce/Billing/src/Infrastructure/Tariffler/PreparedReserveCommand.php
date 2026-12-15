<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Tariffler\Quotas\Data\PreparedReservation;

final readonly class PreparedReserveCommand
{
    public function __construct(public PreparedReservation $command) {}
}
