<?php

declare(strict_types=1);

namespace Contingent;

use Contingent\Infrastructure\Providers\ContingentServiceProviderRegistration;

/**
 * Thin composition root for Contingent (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in ContingentServiceProviderRegistration.
 */
final class ContingentServiceProvider extends ContingentServiceProviderRegistration {}
