<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Billing\Application\Gate\ReleaseReservation;
use Billing\Application\Gate\ReserveCredits;
use Billing\Contracts\CreditGate;
use Billing\Contracts\CreditGateSubject;
use Billing\Contracts\GateDecision;
use Platform\Domain\Models\ModelSnapshot;

final readonly class CreditGateService implements CreditGate
{
    public function __construct(
        private ReserveCredits $reserveCredits,
        private ReleaseReservation $releaseReservation,
    ) {}

    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        return $this->reserveCredits->execute(
            subject: $subject,
            agentCode: $agentCode,
            estimate: ModelSnapshot::numericFromScalar($estimate),
        );
    }

    public function release(string $taskId): void
    {
        $this->releaseReservation->execute(taskId: $taskId);
    }
}
