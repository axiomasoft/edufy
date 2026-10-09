<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class RefundPurchase
{
    public function __construct(private StateMachinePort|false|null $machines = null, private TenantContext|false|null $tenant = null) {}

    public function execute(string $purchaseId, ?string $actorId = null): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.refundpurchase.execute');
        \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(fn (): string => \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
            edge: 'course.refund',
            subjectType: 'mkt_purchase',
            subjectId: $purchaseId,
            actorId: $actorId,
        ));
    }

    /** @param array<string, mixed> $subject */
    public function recorded(array $subject): null
    {
        $purchaseId = $subject['id'] ?? null;
        if (! is_string($purchaseId)) {
            return null;
        }

        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.actions.refundpurchase.recorded');
        DB::transaction(function () use ($purchaseId): void {
            $purchase = MktPurchase::query()->lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->status === MktPurchaseStatus::Refunded) {
                return;
            }

            if ($purchase->status !== MktPurchaseStatus::Paid) {
                return;
            }

            $authorProfileId = MktListing::query()->whereKey($purchase->listing_id)->value('author_profile_id');
            if (! is_string($authorProfileId)) {
                return;
            }

            app(AuthorLedger::class)->recordRefundReversal(purchase: $purchase, authorProfileId: $authorProfileId);
        });

        return null;
    }
}
