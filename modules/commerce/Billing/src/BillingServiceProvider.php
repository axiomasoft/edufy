<?php

declare(strict_types=1);

namespace Billing;

use Billing\Infrastructure\Providers\BillingServiceProviderRegistration;

/**
 * Thin composition root for Billing (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in BillingServiceProviderRegistration.
 */
final class BillingServiceProvider extends BillingServiceProviderRegistration {}
