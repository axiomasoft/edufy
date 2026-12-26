<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Sellables;

use Billing\Contracts\Segments\CanonicalRef;
use Commerz\Context\CommerceContext;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Commerz\Money\Money;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Illuminate\Support\Str;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;
use Marketplace\Domain\Market\Models\MktListing;

final readonly class EdufyMarketplaceSellableProvider implements SellableProvider
{
    public const string KEY = 'edufy.listing';

    private const string STUDENT_GROUP_PREFIX = 'edufy.student.';

    public function __construct(private PurchaseAdmissionPort $purchaseAdmission) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function resolve(array $refs, CommerceContext $context): array
    {
        $ids = [];
        foreach ($refs as $ref) {
            if ($ref->type === self::KEY && Str::isUuid($ref->id)) {
                $ids[] = $ref->id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $listings = MktListing::query()->whereKey($ids)->get()->keyBy('id');
        $snapshots = [];
        foreach ($refs as $ref) {
            $listing = $listings->get(strtolower($ref->id));
            if ($ref->type !== self::KEY || $listing === null) {
                continue;
            }

            $decision = $this->purchaseAdmission->admit(self::request($ref, $context->customer, $context->customerGroups));
            $price = $listing->price === null ? null : Money::of($listing->price, $listing->currency);
            $snapshots[(string) $ref] = new SellableSnapshot(
                ref: $ref,
                sku: (string) $ref,
                name: 'Course '.$listing->course_id,
                kind: $listing->kind === 'live' ? SellableKind::Service : SellableKind::Digital,
                requiresShipping: false,
                purchasable: $decision->allowed && $price !== null,
                unavailableReason: $decision->reason ?? ($price === null ? 'marketplace.price_required' : null),
                basePrice: $price,
                sellerRef: SellerRef::of('seller', 'tutor_'.$listing->author_profile_id),
            );
        }

        return $snapshots;
    }

    /** @param list<string> $customerGroups */
    public static function request(SellableRef $ref, ?CustomerRef $customer, array $customerGroups = []): PurchaseAdmissionRequest
    {
        [$buyer, $student] = self::participants($customer, $customerGroups);

        return new PurchaseAdmissionRequest('listing', $ref->id, $buyer, $student);
    }

    public static function studentGroup(string $studentId): string
    {
        CanonicalRef::assertUuid($studentId);

        return self::STUDENT_GROUP_PREFIX.$studentId;
    }

    /**
     * @param  list<string>  $customerGroups
     * @return array{?string, ?string}
     */
    public static function participants(?CustomerRef $customer, array $customerGroups = []): array
    {
        $buyer = CanonicalRef::commerzUserId((string) $customer);
        if ($buyer !== null) {
            // Commerz carries customer groups through cart persistence and quote reconstruction.
            $selected = array_values(array_filter($customerGroups, static fn (string $group): bool => str_starts_with($group, self::STUDENT_GROUP_PREFIX)));
            $student = count($selected) === 1 ? substr($selected[0], strlen(self::STUDENT_GROUP_PREFIX)) : '';

            return [$buyer, Str::isUuid($student) ? strtolower($student) : null];
        }

        // Existing carts can still contain the legacy combined reference.
        if ($customer?->type === 'edufy.family') {
            $ids = explode('/', $customer->id);
            if (count($ids) === 2 && Str::isUuid($ids[0]) && Str::isUuid($ids[1])) {
                return [strtolower($ids[0]), strtolower($ids[1])];
            }
        }
        if ($customer?->type === 'edufy' && Str::isUuid($customer->id)) {
            $account = strtolower($customer->id);

            return [$account, $account];
        }

        return [null, null];
    }
}
