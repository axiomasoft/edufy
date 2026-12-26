<?php

declare(strict_types=1);

namespace Billing\Application\Gate;

use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditGateSubject;
use Billing\Contracts\GateDecision;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Infrastructure\Gate\OverdueInvoiceChecker;
use Billing\Infrastructure\Ledger\AccountRowLock;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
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

        RuntimeOwnerAdmission::requireFor('commerce.application.gate.reservecredits.execute', 'commerce');
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Credit gate reservation requires an active database transaction.');
        }

        $accountId = RuntimeOwnerAdmission::resolveCollaborator($this->accounts, CreditAccountResolver::class)->resolve(subject: $subject);
        if ($accountId === null) {
            RuntimeOwnerAdmission::resolveCollaborator($this->metrics, GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'no_account');
        }

        if (RuntimeOwnerAdmission::resolveCollaborator($this->overdue, OverdueInvoiceChecker::class)->blocksNewAi(accountId: $accountId)) {
            RuntimeOwnerAdmission::resolveCollaborator($this->metrics, GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'overdue_invoice');
        }

        $account = RuntimeOwnerAdmission::resolveCollaborator($this->lock, AccountRowLock::class)->lock(accountId: $accountId);
        $available = ModelSnapshot::numericFromScalar(RuntimeOwnerAdmission::resolveCollaborator($this->available, ComputeAvailableCredits::class)->execute(account: $account));
        if (bccomp($estimate, $available, 4) > 0) {
            RuntimeOwnerAdmission::resolveCollaborator($this->metrics, GateMetrics::class)->recordDenial();

            return GateDecision::denied(reason: 'insufficient_credits');
        }

        return GateDecision::reserved(accountId: $accountId);
    }
}
