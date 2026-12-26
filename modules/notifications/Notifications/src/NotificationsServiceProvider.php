<?php

declare(strict_types=1);

namespace Notifications;

use Notifications\Infrastructure\Providers\NotificationsServiceProviderRegistration;

/**
 * Thin composition root for Notifications (<=160 LOC, zero I/O in register()).
 * Full binding/wire/lifecycle wiring lives in NotificationsServiceProviderRegistration.
 */
final class NotificationsServiceProvider extends NotificationsServiceProviderRegistration {}
