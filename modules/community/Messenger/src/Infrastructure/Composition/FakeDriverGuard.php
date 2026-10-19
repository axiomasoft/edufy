<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;

/** Development fixtures must never return successful production effects. */
final class FakeDriverGuard
{
    public static function assertAllowed(): void
    {
        if (app()->environment('production')) {
            throw new CapabilityUnavailable('community.drivers.messenger', 'community', 'production_fake_forbidden');
        }
    }
}
