<?php

declare(strict_types=1);

namespace Billing\Contracts;

use Closure;
use Throwable;

/** Hook port allowing commerce modules to react to billing webhook steps. */
interface WebhookProcessingObserverPort
{
    public function afterStep(string $step): void;

    /** @param Closure(): void $listener */
    public function listen(string $step, Closure $listener): void;

    public function failAt(string $step, Throwable $error): void;

    public function reset(): void;
}
