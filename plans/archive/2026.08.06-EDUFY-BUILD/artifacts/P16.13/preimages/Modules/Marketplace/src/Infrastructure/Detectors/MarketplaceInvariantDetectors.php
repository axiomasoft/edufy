<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Detectors;

use Identity\Contracts\ParentRelationshipReader;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Enums\MktPurchaseStatus;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktPurchase;
use Marketplace\Domain\Market\Models\MktSubmission;
use Marketplace\Domain\Market\Services\PurchaseGuard;

final class MarketplaceInvariantDetectors
{
    /** @return list<string> purchase ids with more than one sale_income row */
    public static function duplicateSaleIncomePurchaseIds(): array
    {
        return DB::table('mkt_author_ledger')
            ->select('purchase_id')
            ->where('entry_type', MktLedgerEntryType::SaleIncome->value)
            ->whereNotNull('purchase_id')
            ->groupBy('purchase_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('purchase_id')
            ->all();
    }

    /** @return list<string> listing ids with more than one non-terminal submission */
    public static function listingsWithMultipleOpenSubmissions(): array
    {
        $open = [
            MktSubmissionStatus::Submitted->value,
            MktSubmissionStatus::Prescreen->value,
            MktSubmissionStatus::InReview->value,
            MktSubmissionStatus::ChangesRequested->value,
        ];

        return MktSubmission::query()
            ->select('listing_id')
            ->whereIn('status', $open)
            ->groupBy('listing_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('listing_id')
            ->all();
    }

    /** @return list<string> published listing ids without an approved latest submission */
    public static function publishedWithoutApprovedSubmission(): array
    {
        $violations = [];
        foreach (DB::table('mkt_listings')->where('status', MktListingStatus::Published->value)->pluck('id') as $listingId) {
            $latest = MktSubmission::query()
                ->where('listing_id', $listingId)
                ->orderByDesc('created_at')
                ->first();
            if ($latest === null || $latest->status !== MktSubmissionStatus::Approved) {
                $violations[] = (string) $listingId;
            }
        }

        return $violations;
    }

    /** @return list<string> purchase ids failing adult + link guard replay */
    public static function invalidBuyerPurchases(PurchaseGuard $guard): array
    {
        $violations = [];
        foreach (MktPurchase::query()->whereIn('status', [MktPurchaseStatus::Pending, MktPurchaseStatus::Paid])->lazyById(100) as $purchase) {
            /** @var MktPurchase $purchase */
            if (! $guard->isBuyerAdult(buyerId: $purchase->buyer_id)) {
                $violations[] = $purchase->id;

                continue;
            }
            if ($purchase->buyer_id !== $purchase->student_id
                && ! app(ParentRelationshipReader::class)->linksParentToStudent(
                    parentId: $purchase->buyer_id,
                    studentId: $purchase->student_id,
                )) {
                $violations[] = $purchase->id;
            }
        }

        return $violations;
    }
}
