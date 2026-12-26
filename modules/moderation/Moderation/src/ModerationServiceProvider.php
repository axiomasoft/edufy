<?php

declare(strict_types=1);

namespace Moderation;

use Moderation\Infrastructure\Providers\ModerationServiceProviderRegistration;

/**
 * Thin composition root for Moderation (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in ModerationServiceProviderRegistration.
 */
final class ModerationServiceProvider extends ModerationServiceProviderRegistration {}
