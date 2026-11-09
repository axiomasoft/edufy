<?php

declare(strict_types=1);

namespace Platform\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** S4: emitted in the writing transaction; consumers mark snapshot rows covering changed_keys stale. */
final class SettingsSnapshotChanged extends DomainEvent
{
    public static function name(): string
    {
        return 'platform.settings.snapshot_changed';
    }

    public static function version(): int
    {
        // Recipient sets are immutable per integration catalog version; v2 introduces service-owned fanout.
        return 2;
    }
}
