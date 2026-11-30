<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Subscriptions;

use Closure;
use Commerz\Subscriptions\Billing\Data\BillingCycle;
use Fiber;
use WeakMap;

final readonly class RenewalConsent
{
    /** @var WeakMap<object, array{string, string, ?string, bool}> Consent for the billing cycle currently on each call stack. */
    private WeakMap $active;

    public function __construct()
    {
        $this->active = new WeakMap;
    }

    public function forCycle(string $cycle, string $customer, ?string $method, bool $allowed, Closure $process): BillingCycle
    {
        $lane = Fiber::getCurrent() ?? $this;
        $previous = $this->active[$lane] ?? null;
        $this->active[$lane] = [$cycle, $customer, $method, $allowed];
        try {
            return $process();
        } finally {
            if ($previous === null) {
                unset($this->active[$lane]);
            } else {
                $this->active[$lane] = $previous;
            }
        }
    }

    public function decision(string $cycle, string $customer, ?string $method): ?bool
    {
        $observed = $this->active[Fiber::getCurrent() ?? $this] ?? null;

        return $observed === null ? null : $observed === [$cycle, $customer, $method, true];
    }
}
