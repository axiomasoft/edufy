<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Sellables;

use Closure;
use Commerz\Context\CommerceContext;
use Commerz\Identity\SellerRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;

final readonly class AiCreditPackSellableProvider implements SellableProvider
{
    /** @param Closure(CommerceContext): ?string $schoolForChannel */
    public function __construct(
        private PurchaseAdmissionPort $purchaseAdmission,
        private Closure $schoolForChannel,
    ) {}

    public function key(): string
    {
        return 'edufy.ai_pack';
    }

    public function resolve(array $refs, CommerceContext $context): array
    {
        $ids = [];
        foreach ($refs as $ref) {
            if ($ref->type === $this->key() && Str::isUuid($ref->id)) {
                $ids[] = $ref->id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $packs = DB::table('mkt_ai_credit_packs')->whereIn('id', $ids)->where('is_active', true)->get()->keyBy('id');
        [$buyer, $student] = EdufyMarketplaceSellableProvider::participants($context->customer, $context->customerGroups);
        $school = $packs->contains('target_segment', 'school_topup') ? ($this->schoolForChannel)($context) : null;
        $snapshots = [];
        foreach ($refs as $ref) {
            $pack = $packs->get(strtolower($ref->id));
            if ($ref->type !== $this->key() || $pack === null) {
                continue;
            }

            $decision = $this->purchaseAdmission->admit(new PurchaseAdmissionRequest(
                'ai_pack', $ref->id, $buyer, $student === $buyer ? null : $student, $pack->target_segment, $school,
            ));
            $snapshots[(string) $ref] = new SellableSnapshot(
                ref: $ref,
                sku: $pack->sku,
                name: $pack->title,
                kind: SellableKind::Digital,
                requiresShipping: false,
                purchasable: $decision->allowed,
                unavailableReason: $decision->reason,
                basePrice: Money::ofMinor((int) $pack->price_minor, Currency::of('RUB')),
                taxClass: $pack->tax_class,
                attributes: [
                    'credits_minor' => (int) $pack->credits_minor,
                    'expires_after_days' => (int) $pack->expires_after_days,
                    'target_segment' => $pack->target_segment,
                ],
                sellerRef: SellerRef::of('seller', 'edufy_platform'),
            );
        }

        return $snapshots;
    }
}
