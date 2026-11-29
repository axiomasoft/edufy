<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Audit;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;
use LogicException;

final readonly class SchoolCreationAuditConsumer
{
    public function __construct(private TenantContext $tenant, private AuditProjector $projector) {}

    public function handle(EventEnvelopeData $event): void
    {
        if ($event->name !== 'schoolorg.school.creation_audited' || $event->schemaVersion !== 1
            || ! Str::isUuid($event->eventId) || ! Str::isUuid($event->schoolId)
            || $event->actor['type'] !== 'user' || ! Str::isUuid($event->actor['id'])) {
            throw new LogicException('Invalid school creation audit envelope.');
        }
        $this->tenant->assertKey(new TenantKey('school', $event->schoolId));

        $payload = $event->payload;
        if (count($payload) !== 4 || ! is_int($payload['audit_id'] ?? null) || $payload['audit_id'] < 1
            || ($payload['action'] ?? null) !== 'admin.school.create' || ($payload['scope_type'] ?? null) !== 'region'
            || ! Str::isUuid($payload['scope_id'] ?? null)) {
            throw new LogicException('Invalid school creation audit payload.');
        }

        $this->projector->project($event->eventId, 'school', $payload['action'], $payload['scope_type'],
            $payload['scope_id'], $payload, $event->occurredAt->format('Y-m-d H:i:s.uP'));
    }
}
