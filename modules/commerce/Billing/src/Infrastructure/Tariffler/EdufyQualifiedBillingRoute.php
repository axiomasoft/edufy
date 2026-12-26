<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\TransactionGuard;
use DateTimeImmutable;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\BillingRouteProof;
use Throwable;

final class EdufyQualifiedBillingRoute implements BillingRouteSupport
{
    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
    {
        TransactionGuard::assertTx0();
        if ($unit !== 'credit' || $priceRef->namespace !== 'billium' || $priceRef->type !== 'price') {
            return null;
        }
        $config = app(EdufyBilliumRustConfig::class);
        $installation = $config->installationRef;
        $environment = $config->environment;
        if ($installation === '' || ! in_array($environment, ['test', 'live'], true)) {
            return null;
        }

        try {
            $claims = app(HostAuthorityCredentials::class)->claims('tariffler-route', [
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

        return new BillingRouteProof($version, new DateTimeImmutable('@'.$claims['expiresAt']), [
            'installationRef' => $installation,
            'sellerRef' => $seller,
            'environment' => $environment,
            'billingAccountRef' => $mapping['billingAccountRef'],
            'customerRef' => $mapping['customerRef'],
            'mappingRef' => $mapping['mappingRef'],
            'priceVersion' => $priceVersion,
        ]);
    }
}
