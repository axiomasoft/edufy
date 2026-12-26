<?php

declare(strict_types=1);

namespace AiCore;

use AiCore\Infrastructure\Providers\AiCoreServiceProviderRegistration;

/**
 * Thin composition root for AiCore (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in AiCoreServiceProviderRegistration.
 */
final class AiCoreServiceProvider extends AiCoreServiceProviderRegistration {}
