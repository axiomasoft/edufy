<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Marketplace\Application\Ports\Identity\ParentRelationshipReader;
use Marketplace\Application\Ports\Identity\StudentAgeReader;
use Marketplace\Domain\Market\Actions\PurchaseListing;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Throwable;

final readonly class PurchaseGuard
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private StudentAgeReader|false|null $studentAge = null,
        private ParentRelationshipReader|false|null $parents = null,
        private LivePurchaseConsentGate|false|null $consent = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function forCreate(array $payload): bool
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.purchaseguard.forCreate');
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

        $ageYears = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->studentAge, \Marketplace\Application\Ports\Identity\StudentAgeReader::class)->ageYears(userId: $studentId);
        if ($ageYears === null) {
            return false;
        }

        if ($listing->age_from !== null && $ageYears < $listing->age_from) {
            return false;
        }

        if ($listing->age_to !== null && $ageYears > $listing->age_to) {
            return false;
        }

        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->consent, \Marketplace\Domain\Market\Services\LivePurchaseConsentGate::class)->allows(
            listingKind: $listing->kind,
            listingId: $listing->id,
            studentId: $studentId,
        );
    }

    public function isBuyerAdult(string $buyerId): bool
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.purchaseguard.isBuyerAdult');
        $threshold = $this->adultThresholdYears();
        if ($threshold === null) {
            return false;
        }

        $ageYears = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->studentAge, \Marketplace\Application\Ports\Identity\StudentAgeReader::class)->ageYears(userId: $buyerId);

        return $ageYears !== null && $ageYears >= $threshold;
    }

    public function adultThresholdYears(): ?int
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.purchaseguard.adultThresholdYears');
        try {
            $explained = \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Marketplace\Application\Ports\Platform\SettingsPort::class)->explain(key: 'marketplace.adult_age_years', scopeIds: []);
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
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.domain.market.services.purchaseguard.buyerLinkedToStudent');
        if ($buyerId === $studentId) {
            return $this->isBuyerAdult(buyerId: $buyerId);
        }

        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->parents, \Marketplace\Application\Ports\Identity\ParentRelationshipReader::class)->linksParentToStudent(parentId: $buyerId, studentId: $studentId);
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
