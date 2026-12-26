<?php

declare(strict_types=1);

namespace Clubs;

use Clubs\Infrastructure\Providers\ClubsServiceProviderRegistration;

/**
 * Thin composition root for Clubs (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in ClubsServiceProviderRegistration.
 */
final class ClubsServiceProvider extends ClubsServiceProviderRegistration {}
