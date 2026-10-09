<?php

declare(strict_types=1);

namespace Edufy\Runtime\Unavailable;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Runtime\CapabilityUnavailable;

/** Interim until the owner-local event registry of B1.1 (pending:B1.1): every call throws before any SQL/IO. */
final class UnavailableEventRegistry implements EventRegistry
{
    public function all(): never
    {
        $this->unavailable();
    }

    public function definition(string $name, int $version): never
    {
        $this->unavailable();
    }

    public function validate(DomainEvent $event): never
    {
        $this->unavailable();
    }

    public function subscriber(string $consumerKey): never
    {
        $this->unavailable();
    }

    private function unavailable(): never
    {
        throw new CapabilityUnavailable('runtime.events.register', 'runtime', 'pending:B1.1');
    }
}
