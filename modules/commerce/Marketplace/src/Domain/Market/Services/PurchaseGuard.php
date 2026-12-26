<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Closure;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;
use Marketplace\Application\Ports\Identity\ParentRelationshipReader;
use Marketplace\Application\Ports\Identity\StudentAgeReader;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionDecision;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Throwable;

final class PurchaseGuard
{
    private ?PurchaseAdmissionRequest $admitted = null;

    private ?PurchaseAdmissionDecision $decision = null;

    public function __construct(
        private readonly SettingsPort|false|null $settings = null,
        private readonly StudentAgeReader|false|null $studentAge = null,
        private readonly ParentRelationshipReader|false|null $parents = null,
    ) {}

    /** @param array<string, mixed> $payload */
    public function forCreate(array $payload): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.purchaseguard.forCreate', 'commerce');
        $admitted = $this->admitted;
        $decision = $this->decision;
        if ($admitted === null || $decision?->studentAge === null
            || ($payload['listing_id'] ?? null) !== $admitted->sellableId
            || ($payload['buyer_id'] ?? null) !== $admitted->buyerId
            || ($payload['student_id'] ?? null) !== $admitted->studentId) {
            return false;
        }

        $listing = MktListing::query()->lockForUpdate()->find($admitted->sellableId);

        return $listing !== null && $listing->status === MktListingStatus::Published
            && $listing->kind === $decision->listingKind
            && ($listing->age_from === null || $decision->studentAge >= $listing->age_from)
            && ($listing->age_to === null || $decision->studentAge <= $listing->age_to);
    }

    /** @param Closure(): string $create */
    public function createAdmitted(PurchaseAdmissionPort $admission, PurchaseAdmissionRequest $request, Closure $create): string
    {
        if ($this->admitted !== null || $request->sellableKind !== 'listing') {
            throw new LogicException('Guard отклонил создание.');
        }

        // Identity and consent are read before the legacy state machine acquires SQL locks.
        $decision = $admission->admit($request);
        if (! $decision->allowed) {
            throw new LogicException($decision->reason === 'marketplace.adult_buyer_required'
                ? 'Policy отклонила создание.' : 'Guard отклонил создание.');
        }

        $this->admitted = $request;
        $this->decision = $decision;
        try {
            return $create();
        } finally {
            $this->admitted = null;
            $this->decision = null;
        }
    }

    public function buyerLinkedToStudent(string $buyerId, string $studentId, ?ParentRelationshipReader $reader = null): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.purchaseguard.buyerLinkedToStudent', 'commerce');

        return RuntimeOwnerAdmission::resolveCollaborator($reader ?? $this->parents, ParentRelationshipReader::class)
            ->linksParentToStudent(parentId: $buyerId, studentId: $studentId);
    }

    public function isBuyerAdult(string $buyerId): bool
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.purchaseguard.isBuyerAdult', 'commerce');
        $threshold = $this->adultThresholdYears();
        if ($threshold === null) {
            return false;
        }

        $ageYears = RuntimeOwnerAdmission::resolveCollaborator($this->studentAge, StudentAgeReader::class)->ageYears(userId: $buyerId);

        return $ageYears !== null && $ageYears >= $threshold;
    }

    public function adultThresholdYears(): ?int
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.purchaseguard.adultThresholdYears', 'commerce');
        try {
            $explained = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->explain(key: 'marketplace.adult_age_years', scopeIds: []);
        } catch (Throwable) {
            return null;
        }

        $source = $explained['source'] ?? null;
        if (is_array($source) && ($source['level'] ?? null) === 'config') {
            return null;
        }

        $value = $explained['value'] ?? null;
        if (! is_int($value) && ! is_numeric($value)) {
            return null;
        }

        $years = (int) $value;

        return $years > 0 ? $years : null;
    }
}
