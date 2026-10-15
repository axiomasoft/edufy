<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Commerce\CreditGate;
use AiCore\Application\Ports\Commerce\CreditGateSubject;
use AiCore\Application\Ports\Commerce\GateDecision;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: commerce capability is not available in the ai service until its C4.2 consumer wiring (pending:C4.2); every call throws before any SQL/IO. */
final class CommerceCreditGate implements CreditGate
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        throw new CapabilityUnavailable('ai.commerce.credit_gate.reserve', 'commerce', 'pending:C4.2');
    }

    public function release(string $taskId): void
    {
        throw new CapabilityUnavailable('ai.commerce.credit_gate.release', 'commerce', 'pending:C4.2');
    }
}
