<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Marketplace\Domain\Market\Services\CommissionResolver;
use Marketplace\Domain\Market\Services\PurchaseGuard;
use Marketplace\Infrastructure\Market\MktPurchaseReadRepository;
use Marketplace\Infrastructure\Market\MktPurchaseStoreRepository;

final readonly class ConfirmPurchasePayment
{
    public function __construct(
        private MktPurchaseReadRepository|false|null $purchases = null,
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function handleByPaymentId(string $paymentId): void
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.confirmpurchasepayment.handleByPaymentId', 'commerce');
        $purchaseId = RuntimeOwnerAdmission::resolveCollaborator($this->purchases, MktPurchaseReadRepository::class)->idForPayment(paymentId: $paymentId);
        if ($purchaseId === null) {
            return;
        }

        $status = MktPurchase::query()->whereKey($purchaseId)->value('status');
        if ($status !== MktPurchaseStatus::Pending) {
            return;
        }

        RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), fn (): string => RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
            edge: 'course.confirm_payment',
            subjectType: 'mkt_purchase',
            subjectId: $purchaseId,
            actorId: null,
            payload: ['_payment_id' => $paymentId],
        ));
    }

    /** @param array<string, mixed> $subject */
    public function recorded(array $subject): null
    {
        $purchaseId = $subject['id'] ?? null;
        if (! is_string($purchaseId)) {
            return null;
        }

        RuntimeOwnerAdmission::requireFor('commerce.domain.market.actions.confirmpurchasepayment.recorded', 'commerce');
        DB::transaction(function () use ($purchaseId): void {
            $purchase = MktPurchase::query()->lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->status === MktPurchaseStatus::Paid) {
                return;
            }

            if ($purchase->status !== MktPurchaseStatus::Pending) {
                return;
            }

            $paidAt = CarbonImmutable::now('UTC');
            if (! app(PurchaseGuard::class)->isBuyerAdult(buyerId: $purchase->buyer_id)) {
                throw new \LogicException('Buyer adulthood must be established at payment.');
            }
            $listing = MktListing::query()->lockForUpdate()->findOrFail($purchase->listing_id);
            $amounts = app(CommissionResolver::class)->amountsForListing(listing: $listing, agreedAmount: $purchase->amount, at: $paidAt);
            $purchase->update($amounts);
            app(MktPurchaseStoreRepository::class)->markPaidAt(purchaseId: $purchaseId, paidAt: $paidAt);
            $purchase->refresh();

            $authorProfileId = MktListing::query()->whereKey($purchase->listing_id)->value('author_profile_id');
            if (! is_string($authorProfileId)) {
                return;
            }

            app(AuthorLedger::class)->recordSaleIncome(purchase: $purchase, authorProfileId: $authorProfileId);
        });

        return null;
    }
}
