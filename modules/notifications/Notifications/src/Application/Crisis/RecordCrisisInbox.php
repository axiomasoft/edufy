<?php

declare(strict_types=1);

namespace Notifications\Application\Crisis;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\DeferredIntent;
use Edufy\Outbox\RecordsIntent;
use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Str;
use LogicException;

/** Only local intent data is returned under the fenced delivery lock; owner reads happen later. */
final readonly class RecordCrisisInbox implements RecordsIntent
{
    public const KIND = 'notifications.crisis.inbox';

    public const CONSUMER = 'notify.route_event';

    public function __construct(private TenantContext $tenant) {}

    public function intent(EventEnvelopeData $event): DeferredIntent
    {
        ServiceCatalog::requireCapability('notifications.crisis.inbox.record', 'notifications');
        if ($event->name !== 'aicore.crisis.detected' || $event->schemaVersion !== 1 || ! Str::isUuid($event->eventId)
            || $event->schoolId === null || $this->tenant->key()->type !== 'school'
            || count($event->payload) !== 2 || array_diff(array_keys($event->payload), ['student_id', 'crisis_event_id']) !== []
            || ! is_string($event->payload['student_id'] ?? null) || ! is_string($event->payload['crisis_event_id'] ?? null)) {
            throw new LogicException('Invalid scoped AI crisis signal.');
        }
        TenantKey::assertColumn($this->tenant, $event->schoolId);
        $reference = new CrisisInboxReference(schoolId: $event->schoolId,
            studentId: $event->payload['student_id'], crisisId: $event->payload['crisis_event_id']);

        return new DeferredIntent(kind: self::KIND, idempotencyKey: $reference->key());
    }
}
