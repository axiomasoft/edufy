<?php

declare(strict_types=1);

namespace Billing\Application\Topup;

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Domain\Models\CreditAccount;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\School;

final readonly class RunAutoTopup
{
    public function __construct(
        private AutoTopupGuard $guard,
        private IssueInvoice $issueInvoice,
        private RegisterPayment $registerPayment,
        private ConfirmPayment $confirmPayment,
        private MarkInvoicePaid $markInvoicePaid,
        private TenantContext $tenant,
    ) {}

    public function execute(string $accountId): ?string
    {
        return $this->tenant->runPlatform(function () use ($accountId): ?string {
            $account = CreditAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null || ! $this->guard->shouldTrigger(account: $account)) {
                return null;
            }

            $package = $this->guard->package(account: $account);
            if ($package === null) {
                return null;
            }

            $schoolId = $account->holder_type === (new School)->getMorphClass()
                ? $account->holder_id
                : null;

            if ($schoolId === null) {
                return null;
            }

            $invoiceId = $this->issueInvoice->execute(
                schoolId: $schoolId,
                amount: $package['amount'],
                items: [[
                    'label' => 'Auto top-up',
                    'credits' => $package['credits'],
                    'amount' => $package['amount'],
                    '_auto_topup' => true,
                ]],
            );

            $paymentId = $this->registerPayment->execute(
                invoiceId: $invoiceId,
                provider: $package['provider'],
                autoTopup: true,
            );

            $this->confirmPayment->execute(paymentId: $paymentId, succeeded: true);
            $this->markInvoicePaid->execute(invoiceId: $invoiceId);

            return $paymentId;
        });
    }
}
