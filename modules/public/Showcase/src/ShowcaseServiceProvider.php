<?php

declare(strict_types=1);

namespace Showcase;

use Showcase\Infrastructure\Providers\ShowcaseServiceProviderRegistration;

/**
 * Thin composition root for Showcase (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in ShowcaseServiceProviderRegistration.
 */
final class ShowcaseServiceProvider extends ShowcaseServiceProviderRegistration {}
