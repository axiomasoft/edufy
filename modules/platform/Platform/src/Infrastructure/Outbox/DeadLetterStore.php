<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Outbox\DeadLetter;

/** Platform dead-letter table. Methods stay on this type so the tenant SQL rule can see them. */
final readonly class DeadLetterStore
{
    private DeadLetter $letters;

    public function __construct(TenantContext $tenant)
    {
        $this->letters = new DeadLetter($tenant, 'domain_event_outbox');
    }

    public function replay(string $eventId): bool
    {
        return $this->letters->replay($eventId);
    }

    public function acknowledge(string $eventId): bool
    {
        return $this->letters->acknowledge($eventId);
    }

    public function alertOverdue(int $minutes): int
    {
        return $this->letters->alertOverdue($minutes);
    }
}
