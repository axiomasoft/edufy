<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditGateSubject;
use Billing\Contracts\GateDecision;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\OverdueInvoiceChecker;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Domain\Models\ModelSnapshot;

final readonly class ReserveCredits
{
    public function __construct(
        private CreditAccountResolver|false|null $accounts = null,
        private AccountRowLock|false|null $lock = null,
        private ComputeAvailableCredits|false|null $available = null,
        private OverdueInvoiceChecker|false|null $overdue = null,
        private GateMetrics|false|null $metrics = null,
    ) {}

    /** @param numeric-string $estimate */
    public function execute(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        $estimate = ModelSnapshot::numericFromScalar($estimate);
        if (bccomp($estimate, '0', 4) <= 0) {
            return GateDecision::reserved(accountId: null);
        }

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.gate.reservecredits.execute');
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Credit gate reservation requires an active database transaction.');
        }

        $accountId = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->accounts, \Billing\Contracts\CreditAccountResolver::class)->resolve(subject: $subject);
        if ($accountId === null) {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->metrics, \Billing\Infrastructure\Gate\GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'no_account');
        }

        if (\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->overdue, \Billing\Infrastructure\Gate\OverdueInvoiceChecker::class)->blocksNewAi(accountId: $accountId)) {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->metrics, \Billing\Infrastructure\Gate\GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'overdue_invoice');
        }

        $account = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->lock, \Billing\Infrastructure\Ledger\AccountRowLock::class)->lock(accountId: $accountId);
        $available = ModelSnapshot::numericFromScalar(\Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->available, \Billing\Application\Gate\ComputeAvailableCredits::class)->execute(account: $account));
        if (bccomp($estimate, $available, 4) > 0) {
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->metrics, \Billing\Infrastructure\Gate\GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'insufficient_credits');
        }

        return GateDecision::reserved(accountId: $accountId);
    }
}
