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
            if ($crisis->notification_receipt_event_id !== null || $crisis->receipt_received_at !== null) {
                return;
            }

            // The verified Notifications inbox time is evidence only. Both SLA endpoints use AiCore now().
            $providerAt = $event->payload['inbox_recorded_at'];
            DB::update(<<<'SQL'
                UPDATE ai_crisis_events
                SET notification_receipt_event_id = ?, parent_notified_at = now(),
                    receipt_received_at = now(), provider_delivered_at = ?,
                    clock_anomaly = (now() < detected_at OR ? < detected_at)
                WHERE id = ? AND student_id = ? AND notification_school_id = ?
                  AND notification_source_event_id = ?
                  AND notification_receipt_event_id IS NULL AND receipt_received_at IS NULL
                SQL, [
                $event->eventId, $providerAt, $providerAt, $crisis->id, $event->payload['student_id'],
                $event->schoolId, $event->payload['source_event_id'],
            ]);
        });
    }
}
