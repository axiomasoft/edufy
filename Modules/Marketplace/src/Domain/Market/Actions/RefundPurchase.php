<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Actions;

use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Services\AuthorLedger;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class RefundPurchase
{
    public function __construct(private StateMachinePort $machines, private TenantContext $tenant) {}

    public function execute(string $purchaseId, ?string $actorId = null): void
    {
        $this->tenant->runPlatform(fn (): string => $this->machines->fire(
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
