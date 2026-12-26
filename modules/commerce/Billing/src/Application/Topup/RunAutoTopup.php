<?php

declare(strict_types=1);

namespace Billing\Application\Topup;

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Invoices\MarkInvoicePaid;
use Billing\Application\Payments\ConfirmPayment;
use Billing\Application\Payments\RegisterPayment;
use Billing\Domain\LegacyMorphTypes;
use Billing\Domain\Models\CreditAccount;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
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
        RuntimeOwnerAdmission::requireFor('commerce.application.topup.runautotopup.execute', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($accountId): ?string {
            // FOR UPDATE lives only until the surrounding transaction ends. Without one, two triggers both pass the balance check.
            return DB::transaction(function () use ($accountId): ?string {
                $account = CreditAccount::query()->lockForUpdate()->find($accountId);
                if ($account === null || ! RuntimeOwnerAdmission::resolveCollaborator($this->guard, AutoTopupGuard::class)->shouldTrigger(account: $account)) {
                    return null;
                }

                $package = RuntimeOwnerAdmission::resolveCollaborator($this->guard, AutoTopupGuard::class)->package(account: $account);
                if ($package === null) {
                    return null;
                }

                $schoolId = $account->holder_type === LegacyMorphTypes::SCHOOL
                    ? $account->holder_id
                    : null;

                if ($schoolId === null) {
                    return null;
                }

                $invoiceId = RuntimeOwnerAdmission::resolveCollaborator($this->issueInvoice, IssueInvoice::class)->execute(
                    schoolId: $schoolId,
                    amount: $package['amount'],
                    items: [[
                        'label' => 'Auto top-up',
                        'credits' => $package['credits'],
                        'amount' => $package['amount'],
                        '_auto_topup' => true,
                    ]],
                );

                $paymentId = RuntimeOwnerAdmission::resolveCollaborator($this->registerPayment, RegisterPayment::class)->execute(
                    invoiceId: $invoiceId,
                    provider: $package['provider'],
                    autoTopup: true,
                );

                RuntimeOwnerAdmission::resolveCollaborator($this->confirmPayment, ConfirmPayment::class)->execute(paymentId: $paymentId, succeeded: true);
                RuntimeOwnerAdmission::resolveCollaborator($this->markInvoicePaid, MarkInvoicePaid::class)->execute(invoiceId: $invoiceId);

                return $paymentId;
            });
        });
    }
}
