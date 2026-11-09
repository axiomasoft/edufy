<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use Throwable;

/**
 * Runs a saved intent outside the delivery transaction. This is not a second delivery retry.
 *
 * @phpstan-type Query Closure(string, list<mixed>): list<object>
 * @phpstan-type Transaction Closure(callable(): list<object>): list<object>
 */
final readonly class IntentWorker
{
    /**
     * @param  Query  $query
     * @param  Transaction  $transaction
     */
    public function __construct(private Closure $query, private Closure $transaction) {}

    /** @param  callable(object): void  $external */
    public function run(callable $external): int
    {
        $claimed = ($this->transaction)(function (): array {
            $rows = ($this->query)(
                "SELECT id::text AS id, event_id::text AS event_id, consumer_key, kind, idempotency_key FROM carrier_intents WHERE state = 'pending' ORDER BY created_at, id FOR UPDATE SKIP LOCKED LIMIT 20",
                [],
            );
            foreach ($rows as $row) {
                ($this->query)("UPDATE carrier_intents SET state = 'submitting' WHERE id = ?::uuid AND state = 'pending'", [$row->id]);
            }

            return $rows;
        });
        $done = 0;
        foreach ($claimed as $row) {
            try {
                $external($row);
                ($this->query)("UPDATE carrier_intents SET state = 'confirmed' WHERE id = ?::uuid AND state = 'submitting'", [$row->id]);
                $done++;
            } catch (Throwable) {
                ($this->query)("UPDATE carrier_intents SET state = 'uncertain' WHERE id = ?::uuid AND state = 'submitting'", [$row->id]);
            }
        }

        return $done;
    }
}
