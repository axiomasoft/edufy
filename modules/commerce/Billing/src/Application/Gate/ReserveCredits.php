<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditGateSubject;
use Billing\Contracts\GateDecision;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\OverdueInvoiceChecker;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Support\Facades\DB;
use LogicException;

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

        OwnerAdmission::require('commerce.application.gate.reservecredits.execute');
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Credit gate reservation requires an active database transaction.');
        }

        $accountId = OwnerAdmission::resolve($this->accounts, CreditAccountResolver::class)->resolve(subject: $subject);
        if ($accountId === null) {
            OwnerAdmission::resolve($this->metrics, GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'no_account');
        }

        if (OwnerAdmission::resolve($this->overdue, OverdueInvoiceChecker::class)->blocksNewAi(accountId: $accountId)) {
            OwnerAdmission::resolve($this->metrics, GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'overdue_invoice');
        }

        $account = OwnerAdmission::resolve($this->lock, AccountRowLock::class)->lock(accountId: $accountId);
        $available = ModelSnapshot::numericFromScalar(OwnerAdmission::resolve($this->available, ComputeAvailableCredits::class)->execute(account: $account));
        if (bccomp($estimate, $available, 4) > 0) {
            OwnerAdmission::resolve($this->metrics, GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'insufficient_credits');
        }

        return GateDecision::reserved(accountId: $accountId);
    }
}
