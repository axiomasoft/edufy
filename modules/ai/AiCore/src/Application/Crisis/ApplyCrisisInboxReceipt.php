<?php

declare(strict_types=1);

namespace AiCore\Application\Crisis;

use AiCore\Domain\Events\NotificationsCrisisInboxDelivered;
use AiCore\Domain\Models\AiCrisisEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\DB;
use LogicException;

/** The fenced receiver commits this local fact together with its inbox/ACK. No owner IO occurs here. */
final readonly class ApplyCrisisInboxReceipt
{
    public const CONSUMER = 'ai.crisis_receipt';

    public function __construct(private TenantContext $tenant, private EventRegistry $registry) {}

    public function handle(EventEnvelopeData $event): void
    {
        ServiceCatalog::requireCapability('ai.application.crisis.applycrisisinboxreceipt.handle', 'ai');
        if ($event->name !== NotificationsCrisisInboxDelivered::name() || $event->schemaVersion !== 1 || $event->schoolId === null) {
            throw new LogicException('Invalid scoped Notifications crisis receipt.');
        }
        TenantKey::assertColumn($this->tenant, $event->schoolId);
        // Reuse the typed local decoder: every field is required, parent proof is a bounded nonempty UUID list.
        new NotificationsCrisisInboxDelivered(tenant: $this->tenant, registry: $this->registry,
            payload: $event->payload, actor: $event->actor, eventId: $event->eventId, occurredAt: $event->occurredAt);

        DB::transaction(function () use ($event): void {
            $crisis = AiCrisisEvent::query()->whereKey($event->payload['crisis_event_id'])
                ->where('ai_crisis_events.student_id', $event->payload['student_id'])
                ->where('ai_crisis_events.notification_school_id', $event->schoolId)
                ->where('ai_crisis_events.notification_source_event_id', $event->payload['source_event_id'])->lockForUpdate()->first();
            if ($crisis === null) {
                throw new LogicException('Receipt does not match the owned crisis source and school.');
            }
            if ($crisis->notification_receipt_event_id !== null) {
                return;
            }
            // Receipt observation is a conservative delivery-latency bound in AI's own clock.
            // A legacy timestamp without a receipt never certifies delivery.
            $crisis->update(['notification_receipt_event_id' => $event->eventId, 'parent_notified_at' => now()]);
        });
    }
}
