<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Contracts\Contracts\Codec;
use Billium\Core\Database\RlsSessionContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\BillingRouteProof;
use Throwable;

final class EdufyQualifiedBillingRoute implements BillingRouteSupport
{
    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
    {
        EdufyDispatchEgress::assertTx0();
        if ($unit !== 'credit' || $priceRef->namespace !== 'billium' || $priceRef->type !== 'price'
            || ! in_array('credit', Codec::forRevision('2027-01')->supportedUnits(), true)) {
            return null;
        }
        $installation = config('billium.installation_ref');
        $environment = config('edufy-billing-host.environment');
        if (! is_string($installation) || $installation === '' || ! in_array($environment, ['test', 'live'], true)) {
            return null;
        }

        try {
            $claims = app(EdufyMerchantCredentials::class)->claims('tariffler-route', [
                $installation, $environment, $basis->key(), $meter, $unit, $priceRef->externalId,
            ]);
        } catch (Throwable) {
            return null;
        }
        $seller = $claims['sellerRef'] ?? null;
        $version = $claims['routeVersion'] ?? null;
        $priceVersion = $claims['priceVersion'] ?? null;
        $mapping = $claims['commercialMapping'] ?? null;
        if (! is_string($seller) || $seller === '' || ! is_string($version) || $version === ''
            || ! is_int($priceVersion) || $priceVersion < 1 || ! is_array($mapping)
            || ! is_string($mapping['billingAccountRef'] ?? null) || $mapping['billingAccountRef'] === ''
            || ! is_string($mapping['customerRef'] ?? null) || $mapping['customerRef'] === ''
            || ! is_string($mapping['mappingRef'] ?? null) || $mapping['mappingRef'] === '') {
            return null;
        }

        $db = DB::connection(config('billium.connection'));
        $accepted = $db->transaction(function () use ($db, $seller, $installation, $environment, $priceRef, $priceVersion): bool {
            RlsSessionContext::applyForValues($db, $installation, $seller, $environment);

            return $db->table('billium_module_state')->where([
                'installation_ref' => $installation, 'module_id' => 'rating', 'state' => 'accepting',
            ])->exists() && $db->table('billium_rating_price_version')->where([
                'seller_ref' => $seller, 'environment' => $environment, 'price_ref' => $priceRef->externalId,
                'version' => $priceVersion, 'unit' => 'credit', 'quantity_scale' => 4,
            ])->exists();
        });

        return $accepted ? new BillingRouteProof($version, new DateTimeImmutable('@'.$claims['expiresAt']), [
            'installationRef' => $installation, 'sellerRef' => $seller, 'environment' => $environment,
            'billingAccountRef' => $mapping['billingAccountRef'], 'customerRef' => $mapping['customerRef'],
            'mappingRef' => $mapping['mappingRef'], 'priceVersion' => $priceVersion,
        ]) : null;
    }
}
