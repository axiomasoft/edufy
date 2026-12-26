<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Str;
use Marketplace\Contracts\Purchase\PurchaseAdmissionDecision;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktListing;

final readonly class PurchaseAdmissionService implements PurchaseAdmissionPort
{
    /**
     * @param  Closure(string): bool  $isBuyerAdult
     * @param  Closure(string): ?int  $ageYears
     * @param  Closure(string, string): bool  $linksParentToStudent
     * @param  Closure(): LivePurchaseConsentGate  $consent
     * @param  Closure(PurchaseAdmissionRequest): bool  $eligibleForPack
     */
    public function __construct(
        private Closure $isBuyerAdult,
        private Closure $ageYears,
        private Closure $linksParentToStudent,
        private Closure $consent,
        private Closure $eligibleForPack,
    ) {}

    public function admit(PurchaseAdmissionRequest $request): PurchaseAdmissionDecision
    {
        $buyer = $request->buyerId;
        if ($buyer === null || ! Str::isUuid($buyer)) {
            return new PurchaseAdmissionDecision(false, 'marketplace.buyer_required');
        }

        try {
            if (! ($this->isBuyerAdult)($buyer)) {
                return new PurchaseAdmissionDecision(false, 'marketplace.adult_buyer_required');
            }

            return match ($request->sellableKind) {
                'listing' => $this->listing($request, $buyer),
                'ai_pack' => ($this->eligibleForPack)($request)
                    ? new PurchaseAdmissionDecision(true)
                    : new PurchaseAdmissionDecision(false, 'marketplace.pack_segment_ineligible'),
                default => new PurchaseAdmissionDecision(false, 'marketplace.unsupported_sellable'),
            };
        } catch (CapabilityUnavailable) {
            return new PurchaseAdmissionDecision(false, 'marketplace.admission_unavailable');
        }
    }

    private function listing(PurchaseAdmissionRequest $request, string $buyer): PurchaseAdmissionDecision
    {
        $listing = Str::isUuid($request->sellableId) ? MktListing::query()->find($request->sellableId) : null;
        if ($listing === null || $listing->status !== MktListingStatus::Published) {
            return new PurchaseAdmissionDecision(false, 'marketplace.listing_unavailable');
        }

        $student = $request->studentId;
        if ($student === null || ! Str::isUuid($student) || ! $this->buyerLinkedToStudent($buyer, $student)) {
            return new PurchaseAdmissionDecision(false, 'marketplace.guardianship_required');
        }

        $age = ($this->ageYears)($student);
        if ($age === null || ($listing->age_from !== null && $age < $listing->age_from)
            || ($listing->age_to !== null && $age > $listing->age_to)) {
            return new PurchaseAdmissionDecision(false, 'marketplace.student_age_ineligible');
        }

        if (! ($this->consent)()->allows(listingKind: $listing->kind, listingId: $listing->id, studentId: $student)) {
            return new PurchaseAdmissionDecision(false, 'marketplace.consent_required');
        }

        return new PurchaseAdmissionDecision(true, studentAge: $age, listingKind: $listing->kind);
    }

    private function buyerLinkedToStudent(string $buyer, string $student): bool
    {
        return $buyer === $student || ($this->linksParentToStudent)($buyer, $student);
    }
}
