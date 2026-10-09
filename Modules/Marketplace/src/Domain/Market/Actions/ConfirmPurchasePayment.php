<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Marketplace\Domain\Market\Services\CommissionResolver;
use Marketplace\Domain\Market\Services\PurchaseGuard;
use Marketplace\Infrastructure\Market\MktPurchaseReadRepository;
use Marketplace\Infrastructure\Market\MktPurchaseStoreRepository;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ConfirmPurchasePayment
{
    public function __construct(
        private MktPurchaseReadRepository|false|null $purchases = null,
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function handleByPaymentId(string $paymentId): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.confirmpurchasepayment.handleByPaymentId');
        $purchaseId = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->purchases, \Marketplace\Infrastructure\Market\MktPurchaseReadRepository::class)->idForPayment(paymentId: $paymentId);
        if ($purchaseId === null) {
            return;
        }

        $status = MktPurchase::query()->whereKey($purchaseId)->value('status');
        if ($status !== MktPurchaseStatus::Pending) {
            return;
        }

        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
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

        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.confirmpurchasepayment.recorded');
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
