<?php

declare(strict_types=1);

namespace Platform;

use Platform\Infrastructure\Providers\PlatformServiceProviderRegistration;

/**
 * Thin composition root for Platform (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in PlatformServiceProviderRegistration.
 * Scheduled lifecycle commands: erasure:run, retention:purge.
 */
final class PlatformServiceProvider extends PlatformServiceProviderRegistration {}
