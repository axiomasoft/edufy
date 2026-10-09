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
        private ReserveCredits|false|null $reserveCredits = null,
        private ReleaseReservation|false|null $releaseReservation = null,
    ) {}

    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->reserveCredits, \Billing\Application\Gate\ReserveCredits::class)->execute(
            subject: $subject,
            agentCode: $agentCode,
            estimate: ModelSnapshot::numericFromScalar($estimate),
        );
    }

    public function release(string $taskId): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->releaseReservation, \Billing\Application\Gate\ReleaseReservation::class)->execute(taskId: $taskId);
    }
}
