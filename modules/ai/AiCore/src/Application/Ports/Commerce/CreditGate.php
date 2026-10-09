<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditGate (owner: commerce); disposition pending:C4.1 (A2.4). */
interface CreditGate
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision;

    public function release(string $taskId): void;
}
