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
use Notifications\Domain\Models\NotificationCategoryRecord;

/** Only the fenced route consumer accepts this versioned producer declaration and local human-delivery intent. */
final readonly class RecordManualCrisisInbox implements RecordsIntent
{
    public const EVENT = 'moderation.crisis.manual_required';

    public const KIND = 'notifications.moderation_crisis.inbox';

    public const CATEGORY = 'moderation_crisis';

    public const CONSUMER = 'notify.route_event';

    public function __construct(private TenantContext $tenant) {}

    public function intent(EventEnvelopeData $event): DeferredIntent
    {
        ServiceCatalog::requireCapability('notifications.moderation_crisis.inbox.record', 'notifications');
        if ($event->name !== self::EVENT || $event->schemaVersion !== 1 || ! Str::isUuid($event->eventId)
            || ! is_string($event->schoolId) || ! Str::isUuid($event->schoolId) || $this->tenant->key()->type !== 'school'
            || count($event->payload) !== 2 || ! is_string($event->payload['report_id'] ?? null) || ! Str::isUuid($event->payload['report_id'])
            || ! in_array($event->payload['trigger_source'] ?? null, ['manual_report_danger', 'manual_moderator_crisis'], true)) {
            throw new LogicException('Invalid scoped mandatory moderation signal.');
        }
        TenantKey::assertColumn($this->tenant, $event->schoolId);
        // This exact E1 contract declares the producer's native floor, without enabling generic category registration.
        $category = NotificationCategoryRecord::query()->firstOrCreate(['key' => self::CATEGORY], [
            'owner_module' => 'moderation', 'is_crisis_floor' => true, 'default_enabled' => true, 'allowed_channels' => ['inapp'],
            'description' => 'Mandatory manual moderation review', 'is_active' => true,
        ]);
        if ($category->owner_module !== 'moderation' || ! $category->is_crisis_floor || ! $category->default_enabled || ! $category->is_active
            || ! in_array('inapp', $category->allowed_channels, true)) {
            throw new LogicException('Mandatory moderation category declaration conflicts with existing configuration.');
        }

        return new DeferredIntent(self::KIND, $event->schoolId.':'.$event->payload['report_id']);
    }
}
