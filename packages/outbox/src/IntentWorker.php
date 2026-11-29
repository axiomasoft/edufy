<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Runs saved intents outside the delivery transaction. Expired claims require reconciliation.
 *
 * @phpstan-type Query Closure(string, list<mixed>): list<object>
 * @phpstan-type Transaction Closure(callable(): list<object>): list<object>
 */
final readonly class IntentWorker
{
    public const int DEFAULT_LIMIT = 1;

    public const int DEFAULT_LEASE_SECONDS = 60;

    /**
     * @param  Query  $query
     * @param  Transaction  $transaction
     */
    public function __construct(private Closure $query, private Closure $transaction) {}

    public function recoverExpired(int $limit = 100): int
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Intent recovery limit must be positive.');
        }

        $recovered = ($this->transaction)(function () use ($limit): array {
            return ($this->query)(
                <<<'SQL'
                WITH expired AS (
                    SELECT id
                    FROM carrier_intents
                    WHERE state = 'submitting'
                      AND (submitting_lease_until IS NULL OR submitting_lease_until <= clock_timestamp())
                    ORDER BY submitting_lease_until NULLS FIRST, id
                    FOR UPDATE SKIP LOCKED
                    LIMIT ?
                )
                UPDATE carrier_intents AS ci
                SET state = 'uncertain',
                    claim_token = NULL,
                    submitting_lease_until = NULL,
                    updated_at = clock_timestamp()
                FROM expired
                WHERE ci.id = expired.id
                  AND ci.state = 'submitting'
                RETURNING ci.id::text AS id
                SQL,
                [$limit],
            );
        });

        return count($recovered);
    }

    /**
     * @param  callable(object): void  $external
     */
    public function run(
        callable $external,
        int $limit = self::DEFAULT_LIMIT,
        int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
    ): int {
        if ($limit < 1 || $leaseSeconds < 1) {
            throw new InvalidArgumentException('IntentWorker limit and leaseSeconds must be positive.');
        }

        $this->recoverExpired();

        $claimed = ($this->transaction)(function () use ($limit, $leaseSeconds): array {
            return ($this->query)(
                <<<'SQL'
                WITH picked AS (
                    SELECT id
                    FROM carrier_intents
                    WHERE state = 'pending'
                    ORDER BY created_at, id
                    FOR UPDATE SKIP LOCKED
                    LIMIT ?
                )
                UPDATE carrier_intents AS ci
                SET state = 'submitting',
                    claim_token = gen_random_uuid(),
                    submitting_lease_until = clock_timestamp() + make_interval(secs => ?),
                    attempt_count = attempt_count + 1,
                    updated_at = clock_timestamp()
                FROM picked
                WHERE ci.id = picked.id
                  AND ci.state = 'pending'
                RETURNING
                    ci.id::text AS id,
                    ci.event_id::text AS event_id,
                    ci.consumer_key,
                    ci.kind,
                    ci.idempotency_key,
                    ci.claim_token::text AS claim_token,
                    ci.attempt_count
                SQL,
                [$limit, $leaseSeconds],
            );
        });

        $done = 0;
        foreach ($claimed as $row) {
            try {
                $external($row);
                $updated = ($this->query)(
                    <<<'SQL'
                    UPDATE carrier_intents
                    SET state = 'confirmed',
                        claim_token = NULL,
                        submitting_lease_until = NULL,
                        updated_at = clock_timestamp()
                    WHERE id = ?::uuid
                      AND state = 'submitting'
                      AND claim_token = ?::uuid
                      AND submitting_lease_until > clock_timestamp()
                    RETURNING id::text AS id
                    SQL,
                    [$row->id, $row->claim_token],
                );
                if ($updated !== []) {
                    $done++;
                }
            } catch (Throwable) {
                ($this->query)(
                    <<<'SQL'
                    UPDATE carrier_intents
                    SET state = 'uncertain',
                        claim_token = NULL,
                        submitting_lease_until = NULL,
                        updated_at = clock_timestamp()
                    WHERE id = ?::uuid
                      AND state = 'submitting'
                      AND claim_token = ?::uuid
                    SQL,
                    [$row->id, $row->claim_token],
                );
            }
        }

        return $done;
    }
}
