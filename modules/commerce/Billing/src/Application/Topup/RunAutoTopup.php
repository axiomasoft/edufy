<?php

declare(strict_types=1);

namespace Billing\Application\Topup;

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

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
        OwnerAdmission::require('commerce.application.topup.runautotopup.execute');

        return OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($accountId): ?string {
            // FOR UPDATE lives only until the surrounding transaction ends. Without one, two triggers both pass the balance check.
            return DB::transaction(function () use ($accountId): ?string {
                $account = CreditAccount::query()->lockForUpdate()->find($accountId);
                if ($account === null || ! OwnerAdmission::resolve($this->guard, AutoTopupGuard::class)->shouldTrigger(account: $account)) {
                    return null;
                }

                $package = OwnerAdmission::resolve($this->guard, AutoTopupGuard::class)->package(account: $account);
                if ($package === null) {
                    return null;
                }

                $schoolId = $account->holder_type === LegacyMorphTypes::SCHOOL
                    ? $account->holder_id
                    : null;

                if ($schoolId === null) {
                    return null;
                }

                $invoiceId = OwnerAdmission::resolve($this->issueInvoice, IssueInvoice::class)->execute(
                    schoolId: $schoolId,
                    amount: $package['amount'],
                    items: [[
                        'label' => 'Auto top-up',
                        'credits' => $package['credits'],
                        'amount' => $package['amount'],
                        '_auto_topup' => true,
                    ]],
                );

                $paymentId = OwnerAdmission::resolve($this->registerPayment, RegisterPayment::class)->execute(
                    invoiceId: $invoiceId,
                    provider: $package['provider'],
                    autoTopup: true,
                );

                OwnerAdmission::resolve($this->confirmPayment, ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);
                OwnerAdmission::resolve($this->markInvoicePaid, MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);

                return $paymentId;
            });
        });
    }
}
