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
        private CreditAccountResolver $accounts,
        private AccountRowLock $lock,
        private ComputeAvailableCredits $available,
        private OverdueInvoiceChecker $overdue,
        private GateMetrics $metrics,
    ) {}

    /** @param numeric-string $estimate */
    public function execute(CreditGateSubject $subject, string $agentCode, string $estimate): GateDecision
    {
        $estimate = ModelSnapshot::numericFromScalar($estimate);
        if (bccomp($estimate, '0', 4) <= 0) {
            return GateDecision::reserved(accountId: null);
        }

        if (DB::transactionLevel() < 1) {
            throw new LogicException('Credit gate reservation requires an active database transaction.');
        }

        $accountId = $this->accounts->resolve(subject: $subject);
        if ($accountId === null) {
            $this->metrics->recordDenial();

            return GateDecision::denied(reason: 'no_account');
        }

        if ($this->overdue->blocksNewAi(accountId: $accountId)) {
            $this->metrics->recordDenial();

            return GateDecision::denied(reason: 'overdue_invoice');
        }

        $account = $this->lock->lock(accountId: $accountId);
        $available = ModelSnapshot::numericFromScalar($this->available->execute(account: $account));
        if (bccomp($estimate, $available, 4) > 0) {
            $this->metrics->recordDenial();

            return GateDecision::denied(reason: 'insufficient_credits');
        }

        return GateDecision::reserved(accountId: $accountId);
    }
}
