<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Outbox\OutboxWriter as CarrierOutboxWriter;

/** Platform outbox table. The carrier writer is final, so this type delegates. */
final readonly class OutboxWriter
{
    private CarrierOutboxWriter $writer;

    public function __construct(EventRegistry $registry, TenantContext $tenant)
    {
        $this->writer = new CarrierOutboxWriter($registry, $tenant, 'domain_event_outbox', true);
    }

    public function append(DomainEvent $event): void
    {
        $this->writer->append($event);
    }
}
