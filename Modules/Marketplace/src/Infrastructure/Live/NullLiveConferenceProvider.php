<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Live;

use Marketplace\Contracts\LiveConferenceProvider;

/** Fail-closed default until an infrastructure driver is wired. */
final readonly class NullLiveConferenceProvider implements LiveConferenceProvider
{
    public function isConfigured(): bool
    {
        return false;
    }
}
