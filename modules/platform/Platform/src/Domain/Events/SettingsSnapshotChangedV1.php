<?php

declare(strict_types=1);

namespace Platform\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** Legacy envelope retained for the original pinned recipient and its pending deliveries. New writes emit v2. */
final class SettingsSnapshotChangedV1 extends DomainEvent
{
    public static function name(): string
    {
        return 'platform.settings.snapshot_changed';
    }
}
