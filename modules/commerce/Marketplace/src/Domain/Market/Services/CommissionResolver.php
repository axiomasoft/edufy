<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Carbon\CarbonImmutable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Marketplace\Domain\Market\Models\MktCommissionScheduleEntry;
use Marketplace\Domain\Market\Models\MktListing;

final readonly class CommissionResolver
{
    /**
     * @return array{commission_rate: string, commission_amount: string, author_amount: string, amount: string}
     */
    public function amountsForListing(MktListing $listing, ?string $agreedAmount = null, ?CarbonImmutable $at = null): array
    {
        $amount = $agreedAmount ?? $listing->price;
        if ($amount === null) {
            throw ValidationException::withMessages(['listing' => 'Listing price is required for purchase.']);
        }

        $amount = DecimalString::of($amount);
        $rate = DecimalString::of($this->resolveRate(listing: $listing, at: $at));
        $commissionAmount = bcmul($amount, $rate, 2);
        $authorAmount = bcsub($amount, $commissionAmount, 2);

        return [
            'amount' => $amount,
            'commission_rate' => $rate,
            'commission_amount' => $commissionAmount,
            'author_amount' => $authorAmount,
        ];
    }

    public function assertAnnouncedRate(string $commissionRate): void
    {
        $now = Carbon::now('UTC');
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.commissionresolver.assertAnnouncedRate', 'commerce');
        $exists = MktCommissionScheduleEntry::query()
            ->where('commission_rate', $commissionRate)
            ->where('effective_at', '<=', $now)
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([
                'commission_rate' => 'Commission rate change requires an announced schedule entry with effective date.',
            ]);
        }
    }

    public function applyListingCommissionRate(string $listingId, string $commissionRate): void
    {
        $this->assertAnnouncedRate(commissionRate: $commissionRate);
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.commissionresolver.applyListingCommissionRate', 'commerce');
        MktListing::query()->whereKey($listingId)->update(['commission_rate' => $commissionRate]);
    }

    private function resolveRate(MktListing $listing, ?CarbonImmutable $at = null): string
    {
        if ($listing->commission_rate !== null) {
            return $listing->commission_rate;
        }

        $now = $at ?? CarbonImmutable::now('UTC');
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.commissionresolver.resolveRate', 'commerce');
        $scheduled = MktCommissionScheduleEntry::query()
            ->where('effective_at', '<=', $now)
            ->orderByDesc('effective_at')
            ->value('commission_rate');

        if (is_int($scheduled)) {
            return (string) $scheduled;
        }
        if (! is_string($scheduled)) {
            throw ValidationException::withMessages(['commission_rate' => 'No effective commission rate is configured.']);
        }

        return $scheduled;
    }
}
