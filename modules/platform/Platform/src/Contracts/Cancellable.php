<?php

declare(strict_types=1);

namespace Platform\Contracts;

/** Только синхронный pre-action режим; через outbox не доставляется. */
interface Cancellable
{
    public function cancel(): void;

    public function isCancelled(): bool;
}
