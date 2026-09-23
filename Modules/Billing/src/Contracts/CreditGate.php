<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface CreditGate
{
    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision;

    public function release(string $taskId): void;
}
