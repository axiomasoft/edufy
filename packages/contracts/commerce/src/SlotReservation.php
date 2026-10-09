<?php

declare(strict_types=1);

namespace Billing\Contracts;

final readonly class SlotReservation
{
    public function __construct(
        public string $taskId,
        public string $agentCode,
        public ?string $creditAccountId,
        public ?string $initiatedBy,
    ) {}
}
