<?php

declare(strict_types=1);

namespace Billing\Application\Topup;

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Domain\Models\CreditAccount;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\School;

final readonly class RunAutoTopup
{
    public function __construct(
        private AutoTopupGuard|false|null $guard = null,
        private IssueInvoice|false|null $issueInvoice = null,
        private RegisterPayment|false|null $registerPayment = null,
        private ConfirmPayment|false|null $confirmPayment = null,
        private MarkInvoicePaid|false|null $markInvoicePaid = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(string $accountId): ?string
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.topup.runautotopup.execute');
        return \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($accountId): ?string {
            $account = CreditAccount::query()->lockForUpdate()->find($accountId);
            if ($account === null || ! \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->guard, \Billing\Application\Topup\AutoTopupGuard::class)->shouldTrigger(account: $account)) {
                return null;
            }

            $package = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->guard, \Billing\Application\Topup\AutoTopupGuard::class)->package(account: $account);
            if ($package === null) {
                return null;
            }

            $schoolId = $account->holder_type === (new School)->getMorphClass()
                ? $account->holder_id
                : null;

            if ($schoolId === null) {
                return null;
            }

            $invoiceId = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->issueInvoice, \Billing\Application\Invoices\IssueInvoice::class)->execute(
                schoolId: $schoolId,
                amount: $package['amount'],
                items: [[
                    'label' => 'Auto top-up',
                    'credits' => $package['credits'],
                    'amount' => $package['amount'],
                    '_auto_topup' => true,
                ]],
            );

            $paymentId = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->registerPayment, \Billing\Application\Payments\RegisterPayment::class)->execute(
                invoiceId: $invoiceId,
                provider: $package['provider'],
                autoTopup: true,
            );

            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->confirmPayment, \Billing\Application\Payments\ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->markInvoicePaid, \Billing\Application\Invoices\MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);

            return $paymentId;
        });
    }
}
