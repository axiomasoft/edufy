<?php

declare(strict_types=1);

namespace Government;

use Government\Infrastructure\Providers\GovernmentServiceProviderRegistration;

/**
 * Thin composition root for Government (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in GovernmentServiceProviderRegistration.
 */
final class GovernmentServiceProvider extends GovernmentServiceProviderRegistration {}
