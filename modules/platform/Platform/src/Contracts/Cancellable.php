<?php

declare(strict_types=1);

namespace Platform\Contracts;

use Edufy\Kernel\Events\NotDurable;

/** Только синхронный pre-action режим; через outbox не доставляется. */
interface Cancellable extends NotDurable
{
    public function cancel(): void;

    public function isCancelled(): bool;
}
