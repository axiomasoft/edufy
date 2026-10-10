<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Read model of the owner's OWN outbox for maintenance detectors (B1.1; e.g. ContentStudio's
 * IllegalModuleStatusTransitionDetector, which formerly queried Platform's DomainEventOutbox). Platform context only.
 */
final readonly class OutboxReader
{
    public function __construct(private TenantContext $tenant) {}

    /** @return list<array<string, mixed>> payloads of this service's outbox events with that name, oldest first */
    public function payloadsByName(string $eventName): array
    {
        if (! $this->tenant->isPlatform()) {
            throw new LogicException('Чтение outbox по имени требует явного платформенного контекста.');
        }
        $out = [];
        foreach (DB::table('domain_event_outbox')->where('name', $eventName)->orderBy('created_at')->orderBy('id')->pluck('payload') as $payload) {
            $decoded = json_decode((string) $payload, true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }
}
