<?php

declare(strict_types=1);

namespace Edufy\Kernel\Events;

/**
 * B1.1: a synchronous pre-action intent (command/prescreen veto). It is never a post-commit fact, so it is never
 * written to an outbox nor delivered through the transport (02-B.md B1.1 step 5).
 */
interface Cancellable
{
    public function cancel(): void;

    public function isCancelled(): bool;
}
