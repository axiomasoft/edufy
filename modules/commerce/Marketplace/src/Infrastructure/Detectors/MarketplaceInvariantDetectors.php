<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Detectors;

use Marketplace\Application\Ports\Identity\ParentRelationshipReader;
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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.marketplaceinvariantdetectors.duplicateSaleIncomePurchaseIds');
        return self::stringIds(DB::table('mkt_author_ledger')
            ->select('purchase_id')
            ->where('entry_type', MktLedgerEntryType::SaleIncome->value)
            ->whereNotNull('purchase_id')
            ->groupBy('purchase_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('purchase_id'));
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

        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.marketplaceinvariantdetectors.listingsWithMultipleOpenSubmissions');
        return self::stringIds(MktSubmission::query()
            ->select('listing_id')
            ->whereIn('status', $open)
            ->groupBy('listing_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('listing_id'));
    }

    /** @return list<string> published listing ids without an approved latest submission */
    public static function publishedWithoutApprovedSubmission(): array
    {
        $violations = [];
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.marketplaceinvariantdetectors.publishedWithoutApprovedSubmission');
        foreach (DB::table('mkt_listings')->where('status', MktListingStatus::Published->value)->pluck('id') as $listingId) {
            if (! is_string($listingId)) {
                throw new \LogicException('Listing id must be a string.');
            }
            $latest = MktSubmission::query()
                ->where('listing_id', $listingId)
                ->orderByDesc('created_at')
                ->first();
            if ($latest === null || $latest->status !== MktSubmissionStatus::Approved) {
                $violations[] = $listingId;
            }
        }

        return $violations;
    }

    /** @return list<string> purchase ids failing adult + link guard replay */
    public static function invalidBuyerPurchases(PurchaseGuard $guard): array
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.marketplaceinvariantdetectors.invalidBuyerPurchases');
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

    /**
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    private static function stringIds(iterable $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new \LogicException('Identifier must be a string.');
            }
            $ids[] = $value;
        }

        return $ids;
    }
}
