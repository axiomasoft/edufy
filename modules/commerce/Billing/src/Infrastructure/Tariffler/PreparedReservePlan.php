<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

final readonly class PreparedReservePlan
{
    public function __construct(
        public string $inputHash,
        public string $authorizationBinding,
        public PreparedReserveCommand $preparedCommand,
    ) {}
}
