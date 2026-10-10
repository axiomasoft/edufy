<?php

declare(strict_types=1);

namespace Edufy\Outbox\Tests\Fixtures;

use Edufy\Kernel\Events\Cancellable;
use Edufy\Kernel\Events\DomainEvent;

/** A pre-action (veto) event: never a post-commit outbox event. */
final class FxVetoRequested extends DomainEvent implements Cancellable
{
    private bool $cancelled = false;

    public static function name(): string
    {
        return 'fx.veto.requested';
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }
}
