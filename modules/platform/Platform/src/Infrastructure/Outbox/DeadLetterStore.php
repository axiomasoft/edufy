<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Tenancy\TenantContext;

final readonly class DeadLetterStore extends \Edufy\Outbox\DeadLetter
{
    public function __construct(TenantContext $tenant)
    {
        parent::__construct($tenant, 'domain_event_outbox');
    }
}
