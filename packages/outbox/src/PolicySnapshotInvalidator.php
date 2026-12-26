<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Runtime\ServiceIdentity;
use LogicException;

/**
 * S4 consumer of platform.settings.snapshot_changed in every carrier service: marks the local policy snapshot rows
 * whose keys meet changed_keys stale. Delivery is at-least-once; carrier_inbox dedups by (event_id, consumer_key)
 * and markStale is monotonic, so a replay or a late older revision changes nothing.
 */
final readonly class PolicySnapshotInvalidator
{
    public const string EVENT_NAME = 'platform.settings.snapshot_changed';

    public const int EVENT_VERSION = 2;

    public function __construct(private PolicySnapshot $snapshot, private InboxDeduplicator $inbox, private ServiceIdentity $service) {}

    public static function consumerKey(string $service): string
    {
        return (new ServiceIdentity($service))->id.'.policy_snapshot_invalidator';
    }

    public function handle(EventEnvelopeData $event): void
    {
        if ($event->name !== self::EVENT_NAME || ! in_array($event->schemaVersion, [1, self::EVENT_VERSION], true)) {
            throw new LogicException('Некорректное событие platform.settings.snapshot_changed.');
        }
        $this->inbox->process($event, self::consumerKey($this->service->id), function (EventEnvelopeData $event): void {
            $revision = $event->payload['revision'] ?? null;
            $keys = $event->payload['changed_keys'] ?? null;
            if (! is_int($revision) || ! is_array($keys) || array_filter($keys, 'is_string') !== $keys) {
                throw new LogicException('Некорректное событие platform.settings.snapshot_changed.');
            }
            $this->snapshot->markStale(array_values($keys), $revision);
        });
    }
}
