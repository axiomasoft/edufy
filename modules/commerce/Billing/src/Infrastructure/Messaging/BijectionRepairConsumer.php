<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Messaging;

use Billing\Infrastructure\Metrics\BillingMetrics;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\InboxDeduplicator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Prepared for authenticated AI delivery; records telemetry, never repairs or settles money. */
final readonly class BijectionRepairConsumer
{
    public const string CONSUMER_KEY = 'billing.bijection_repair';

    public function __construct(private InboxDeduplicator $inbox, private BillingMetrics $metrics, private TenantContext $tenant) {}

    public function handle(EventEnvelopeData $event): string
    {
        if ($event->name !== 'aicore.credit.bijection_repair' || $event->schemaVersion !== 1) {
            return 'ignored';
        }
        $p = $event->payload;
        $fields = ['kind', 'account_id', 'task_id', 'entry_id'];
        if (array_diff($fields, array_keys($p)) !== [] || array_diff(array_keys($p), $fields) !== []
            || ! in_array($p['kind'], ['task_backfill', 'orphan_adjustment'], true)) {
            throw new LogicException('Invalid AI credit bijection repair facts.');
        }
        foreach ([$event->eventId, $p['account_id'], $p['task_id'], $p['entry_id'], ...($event->schoolId === null ? [] : [$event->schoolId])] as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('AI credit bijection repair IDs must be UUIDs.');
            }
        }
        $this->tenant->assertKey($event->schoolId === null ? TenantKey::platform() : new TenantKey('school', $event->schoolId));
        $processed = $this->inbox->process($event, self::CONSUMER_KEY, function (): void {
            // Cache telemetry cannot participate in SQL rollback. The durable inbox is the receipt;
            // publish the metric only after the outermost commit. Redelivery does not increment it.
            DB::afterCommit(fn () => $this->metrics->recordBijectionRepair());
        });

        return $processed ? 'recorded' : 'duplicate';
    }
}
