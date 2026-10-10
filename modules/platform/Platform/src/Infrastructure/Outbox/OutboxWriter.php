<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class OutboxWriter extends \Edufy\Outbox\OutboxWriter
{
    public function __construct(EventRegistry $registry, TenantContext $tenant)
    {
        parent::__construct($registry, $tenant, 'domain_event_outbox', true);
    }
}
