<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditGate (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
interface CreditGate
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision;

    public function release(string $taskId): void;
}
