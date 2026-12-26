<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use LogicException;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;

final class SellerTenantSelection
{
    public static function forSeller(string $seller): Selection
    {
        $profile = new ProfileRef('laravel-scoped', 1);
        $defaultSeller = (string) config('billium_rust.default_seller_ref', config('edufy-billing-host.default_seller_ref', 'seller:edufy_platform'));
        if ($seller === $defaultSeller) {
            return Selection::central($profile);
        }
        if (preg_match('/\Aseller:(school|ministry):(.+)\z/', $seller, $parts) === 1) {
            return Selection::tenant(new IsolationIdentity($parts[1], $parts[2]), $profile);
        }
        throw new LogicException('Unrecognized financial seller');
    }
}
