<?php

declare(strict_types=1);

namespace Marketplace;

use Marketplace\Infrastructure\Providers\MarketplaceServiceProviderRegistration;

/**
 * Thin composition root for Marketplace (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in MarketplaceServiceProviderRegistration.
 */
final class MarketplaceServiceProvider extends MarketplaceServiceProviderRegistration {}
