<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Composition;

use Edufy\Runtime\CapabilityUnavailable;

/** Local fixtures cannot stand in for a missing production provider. */
final class FakeProviderGuard
{
    public static function assertAllowed(string $provider): void
    {
        if (app()->environment('production')) {
            throw new CapabilityUnavailable('ai.providers.'.$provider, 'ai', 'production_fake_forbidden');
        }
    }
}
