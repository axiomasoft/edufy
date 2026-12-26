<?php

declare(strict_types=1);

namespace Social;

use Social\Infrastructure\Providers\SocialServiceProviderRegistration;

/**
 * Thin composition root for Social (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in SocialServiceProviderRegistration.
 */
final class SocialServiceProvider extends SocialServiceProviderRegistration {}
