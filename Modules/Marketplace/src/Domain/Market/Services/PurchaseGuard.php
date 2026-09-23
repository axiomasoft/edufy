<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Identity\Contracts\ParentRelationshipReader;
use Identity\Contracts\StudentAgeReader;
use Marketplace\Domain\Market\Actions\PurchaseListing;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Platform\Contracts\SettingsPort;
use Throwable;

final readonly class PurchaseGuard
{
    public function __construct(
        private SettingsPort $settings,
        private StudentAgeReader $studentAge,
        private ParentRelationshipReader $parents,
        private LivePurchaseConsentGate $consent,
    ) {}

    /** @param array<string, mixed> $payload */
    public function forCreate(array $payload): bool
    {
        if (! $this->invokedByPurchaseListing()) {
            return false;
        }

        $listingId = $payload['listing_id'] ?? null;
        $buyerId = $payload['buyer_id'] ?? null;
        $studentId = $payload['student_id'] ?? null;
        if (! is_string($listingId) || ! is_string($buyerId) || ! is_string($studentId)) {
            return false;
        }

        $listing = MktListing::query()->find($listingId);
        if ($listing === null || $listing->status !== MktListingStatus::Published) {
            return false;
        }

        if (! $this->buyerLinkedToStudent(buyerId: $buyerId, studentId: $studentId)) {
            return false;
        }

        $ageYears = $this->studentAge->ageYears(userId: $studentId);
        if ($ageYears === null) {
            return false;
        }

        if ($listing->age_from !== null && $ageYears < $listing->age_from) {
            return false;
        }

        if ($listing->age_to !== null && $ageYears > $listing->age_to) {
            return false;
        }

        return $this->consent->allows(
            listingKind: $listing->kind,
            listingId: $listing->id,
            studentId: $studentId,
        );
    }

    public function isBuyerAdult(string $buyerId): bool
    {
        $threshold = $this->adultThresholdYears();
        if ($threshold === null) {
            return false;
        }

        $ageYears = $this->studentAge->ageYears(userId: $buyerId);

        return $ageYears !== null && $ageYears >= $threshold;
    }

    public function adultThresholdYears(): ?int
    {
        try {
            $explained = $this->settings->explain(key: 'marketplace.adult_age_years', scopeIds: []);
        } catch (Throwable) {
            return null;
        }

        $source = $explained['source'] ?? null;
        if (is_array($source) && ($source['level'] ?? null) === 'config') {
            return null;
        }

        $value = $explained['value'];
        if (! is_int($value) && ! is_numeric($value)) {
            return null;
        }

        $years = (int) $value;

        return $years > 0 ? $years : null;
    }

    private function buyerLinkedToStudent(string $buyerId, string $studentId): bool
    {
        if ($buyerId === $studentId) {
            return $this->isBuyerAdult(buyerId: $buyerId);
        }

        return $this->parents->linksParentToStudent(parentId: $buyerId, studentId: $studentId);
    }

    private function invokedByPurchaseListing(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === PurchaseListing::class) {
                return true;
            }
        }

        return false;
    }
}
