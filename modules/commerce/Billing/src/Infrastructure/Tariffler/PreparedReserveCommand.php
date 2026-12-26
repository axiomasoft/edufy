<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Tariffler\Quotas\Data\PreparedReserveCommand as UpstreamPreparedReserveCommand;

final readonly class PreparedReserveCommand
{
    public function __construct(public UpstreamPreparedReserveCommand $command) {}
}
