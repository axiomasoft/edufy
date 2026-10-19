<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Gate;

use Billing\Application\Gate\ReleaseReservation;
use Billing\Application\Gate\ReserveCredits;
use Billing\Contracts\CreditGate;
use Billing\Contracts\CreditGateSubject;
use Billing\Contracts\GateDecision;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class CreditGateService implements CreditGate
{
    public function __construct(
        private ReserveCredits|false|null $reserveCredits = null,
        private ReleaseReservation|false|null $releaseReservation = null,
    ) {}

    public function reserve(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        return OwnerAdmission::resolve($this->reserveCredits, ReserveCredits::class)->execute(
            subject: $subject,
            agentCode: $agentCode,
            estimate: ModelSnapshot::numericFromScalar($estimate),
        );
    }

    public function release(string $taskId): void
    {
        OwnerAdmission::resolve($this->releaseReservation, ReleaseReservation::class)->execute(taskId: $taskId);
    }
}
