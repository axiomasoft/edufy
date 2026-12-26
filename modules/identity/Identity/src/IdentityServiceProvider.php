<?php

declare(strict_types=1);

namespace Identity;

use Identity\Infrastructure\Providers\IdentityServiceProviderRegistration;

/**
 * Thin composition root for Identity (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in IdentityServiceProviderRegistration.
 */
final class IdentityServiceProvider extends IdentityServiceProviderRegistration {}
