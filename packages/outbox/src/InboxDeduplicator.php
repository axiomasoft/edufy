<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Local dedup on the consumer connection. The handler runs in the same transaction as the inbox insert. */
final readonly class InboxDeduplicator
{
    public function __construct(private string $table = 'carrier_inbox') {}

    public function process(EventEnvelopeData $event, string $consumerKey, callable $handler): bool
    {
        return DB::transaction(function () use ($event, $consumerKey, $handler): bool {
            $claimed = DB::table($this->table)->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'event_id' => $event->eventId,
                'consumer_key' => $consumerKey,
                'processed_at' => now(),
                'created_at' => now(),
            ]);
            if ($claimed === 0) {
                return false;
            }
            $handler($event);

            return true;
        });
    }
}
