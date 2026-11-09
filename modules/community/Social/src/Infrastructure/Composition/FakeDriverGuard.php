<?php

declare(strict_types=1);

namespace Social\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;

/** Development fixtures must never return successful production effects. */
final class FakeDriverGuard
{
    public static function assertAllowed(): void
    {
        if (app()->environment('production')) {
            throw new CapabilityUnavailable('community.drivers.social', 'community', 'production_fake_forbidden');
        }
    }
}
