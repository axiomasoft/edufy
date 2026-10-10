<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Owner-local inbox (B1.1, moved from Platform): one effect per (event_id, consumer_key) on the consumer's own connection. */
final readonly class InboxDeduplicator
{
    /**
     * Эффект БД и durable intent внешнего эффекта пишутся на том же default connection.
     * afterCommit лишь ускоряет внешний эффект: callback не является надёжным носителем намерения.
     */
    public function process(EventEnvelopeData $event, string $consumerKey, callable $handler): bool
    {
        return DB::transaction(function () use ($event, $consumerKey, $handler): bool {
            $claimed = DB::table('domain_event_inbox')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'event_id' => $event->eventId, 'consumer_key' => $consumerKey,
                'processed_at' => now(), 'created_at' => now(),
            ]);
            if ($claimed === 0) {
                return false;
            }
            $handler($event);

            return true;
        });
    }
}
