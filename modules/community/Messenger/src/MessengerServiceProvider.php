<?php

declare(strict_types=1);

namespace Messenger;

use Messenger\Infrastructure\Providers\MessengerServiceProviderRegistration;

/**
 * Thin composition root for Messenger (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in MessengerServiceProviderRegistration.
 */
final class MessengerServiceProvider extends MessengerServiceProviderRegistration {}
