<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/SlotReservation (owner: commerce); disposition pending:C4.1 (A2.4). */
final readonly class SlotReservation
{
    public function __construct(
        public string $taskId,
        public string $agentCode,
        public ?string $creditAccountId,
        public ?string $initiatedBy,
    ) {}
}
