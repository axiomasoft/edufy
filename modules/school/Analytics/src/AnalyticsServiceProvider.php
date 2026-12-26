<?php

declare(strict_types=1);

namespace Analytics;

use Analytics\Infrastructure\Providers\AnalyticsServiceProviderRegistration;

/**
 * Thin composition root for Analytics (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in AnalyticsServiceProviderRegistration.
 */
final class AnalyticsServiceProvider extends AnalyticsServiceProviderRegistration {}
