<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Providers;

use Commerz\Outbox\Contracts\OutboxConsumer;
use Commerz\Plugins\CorePlugin;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Sales\Gateways\Contracts\PaymentGateway;
use Marketplace\Infrastructure\Commerz\Gateways\BilliumB2bInvoiceGateway;
use Marketplace\Infrastructure\Commerz\Gateways\BilliumPaymentGateway;
use Marketplace\Infrastructure\Commerz\Outbox\EdufyCommerceOutboxConsumer;
use Marketplace\Infrastructure\Commerz\Sellables\AiCreditPackSellableProvider;
use Marketplace\Infrastructure\Commerz\Sellables\EdufyMarketplaceSellableProvider;
use Marketplace\Infrastructure\Commerz\Sellables\TariffPlanSellableProvider;
use Marketplace\Infrastructure\Commerz\Sellables\TutorPackageSellableProvider;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

// Packman discovers this host contribution through the Marketplace service provider.
final class EdufySellablesPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'edufy.marketplace', version: '0.1.0', requires: [CorePlugin::ID, 'commerz.sales']);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contribute(PaymentGateway::KIND, BilliumPaymentGateway::class);
        $registrar->contribute(PaymentGateway::KIND, BilliumB2bInvoiceGateway::class);
        $registrar->contribute(OutboxConsumer::KIND, EdufyCommerceOutboxConsumer::class);
        foreach ([
            AiCreditPackSellableProvider::class,
            EdufyMarketplaceSellableProvider::class,
            TariffPlanSellableProvider::class,
            TutorPackageSellableProvider::class,
        ] as $provider) {
            $registrar->contribute(SellableProvider::KIND, $provider);
        }
    }
}
