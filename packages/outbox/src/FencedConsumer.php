<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use PDOException;
use Throwable;

/**
 * One delivery, one consumer. The lease is checked before the inbox row and the local effect,
 * and those three commits are one transaction. A rollback does not itself change retry state.
 *
 * @phpstan-type Query Closure(string, list<mixed>): list<object>
 * @phpstan-type Transaction Closure(callable(): string): string
 */
final readonly class FencedConsumer
{
    public const int MAX_ATTEMPTS = 12;

    public const int BACKOFF_CAP_SECONDS = 3600;

    /** Inbox retention must cover every retry, not only the common ones. */
    public const int RETENTION_SECONDS = 14 * 24 * 3600;

    /**
     * @param  Query  $query
     * @param  Transaction  $transaction
     */
    public function __construct(private Closure $query, private Closure $transaction) {}

    public static function retentionCoversReplay(): bool
    {
        return self::MAX_ATTEMPTS * self::BACKOFF_CAP_SECONDS <= self::RETENTION_SECONDS;
    }

    /**
     * @param  callable(string, int): bool  $known
     * @param  callable(object): mixed  $handler
     */
    public function consume(string $consumerKey, callable $known, callable $handler): string
    {
        $claimed = ($this->query)(
            'SELECT event_id::text AS event_id, lease_token::text AS lease_token FROM integration.claimdelivery(?)',
            [$consumerKey],
        );
        if ($claimed === []) {
            return 'empty';
        }

        return $this->apply(
            eventId: (string) $claimed[0]->event_id,
            token: (string) $claimed[0]->lease_token,
            consumerKey: $consumerKey,
            known: $known,
            handler: $handler,
        );
    }

    /**
     * @param  callable(string, int): bool  $known
     * @param  callable(object): mixed  $handler
     */
    public function apply(string $eventId, string $token, string $consumerKey, callable $known, callable $handler): string
    {
        try {
            return ($this->transaction)(function () use ($eventId, $token, $consumerKey, $known, $handler): string {
                $locked = ($this->query)(
                    'SELECT event_id::text AS event_id, name, version, payload::text AS payload, aggregate_id, aggregate_revision, cursor_revision, occurred_at, actor_type, actor_id::text AS actor_id, school_id::text AS school_id, traceparent FROM integration.lockdelivery(?::uuid, ?, ?::uuid)',
                    [$eventId, $consumerKey, $token],
                );
                if ($locked === []) {
                    return 'fence';
                }
                $row = $locked[0];
                if (! $known((string) $row->name, (int) $row->version)) {
                    ($this->query)('SELECT integration.quarantine(?::uuid, ?, ?::uuid)', [$eventId, $consumerKey, $token]);

                    return 'quarantine';
                }
                $revision = $row->aggregate_revision === null ? null : (int) $row->aggregate_revision;
                $cursor = $row->cursor_revision === null ? null : (int) $row->cursor_revision;
                if ($revision !== null && (($cursor === null && $revision > 1) || ($cursor !== null && $revision > $cursor + 1))) {
                    ($this->query)('SELECT integration.releasedelivery(?::uuid, ?, ?::uuid)', [$eventId, $consumerKey, $token]);

                    return 'gap';
                }
                if ($revision !== null && $cursor !== null && $revision <= $cursor) {
                    ($this->query)('SELECT integration.ackdelivery(?::uuid, ?, ?::uuid, ?)', [$eventId, $consumerKey, $token, 'stale']);

                    return 'stale';
                }
                $existing = ($this->query)(
                    'SELECT id::text AS id FROM carrier_inbox WHERE event_id = ?::uuid AND consumer_key = ?',
                    [$eventId, $consumerKey],
                );
                if ($existing !== []) {
                    ($this->query)('SELECT integration.ackdelivery(?::uuid, ?, ?::uuid, ?)', [$eventId, $consumerKey, $token, 'applied']);

                    return 'duplicate';
                }
                $result = $handler($row);
                $disposition = $result instanceof DeferredIntent ? 'deferred' : 'applied';
                $inserted = ($this->query)(
                    'INSERT INTO carrier_inbox (id, event_id, consumer_key, processed_at, created_at, disposition, aggregate_id, aggregate_revision) VALUES (gen_random_uuid(), ?::uuid, ?, clock_timestamp(), clock_timestamp(), ?, ?, ?) ON CONFLICT (event_id, consumer_key) DO NOTHING RETURNING id::text AS id',
                    [$eventId, $consumerKey, $disposition, $row->aggregate_id, $revision],
                );
                if ($inserted === []) {
                    ($this->query)('SELECT integration.ackdelivery(?::uuid, ?, ?::uuid, ?)', [$eventId, $consumerKey, $token, 'applied']);

                    return 'duplicate';
                }
                if ($result instanceof DeferredIntent) {
                    ($this->query)(
                        'INSERT INTO carrier_intents (id, event_id, consumer_key, kind, state, idempotency_key, created_at) VALUES (gen_random_uuid(), ?::uuid, ?, ?, ?, ?, clock_timestamp())',
                        [$eventId, $consumerKey, $result->kind, 'pending', $result->idempotencyKey],
                    );
                    ($this->query)('SELECT integration.ackdelivery(?::uuid, ?, ?::uuid, ?)', [$eventId, $consumerKey, $token, 'deferred']);

                    return 'deferred';
                }
                ($this->query)('SELECT integration.ackdelivery(?::uuid, ?, ?::uuid, ?)', [$eventId, $consumerKey, $token, 'applied']);

                return 'applied';
            });
        } catch (Throwable $error) {
            if ($this->sqlState($error) === '42501') {
                throw $error;
            }
            try {
                ($this->query)('SELECT integration.retrydelivery(?::uuid, ?, ?::uuid)', [$eventId, $consumerKey, $token]);
            } catch (Throwable $retry) {
                if ($this->sqlState($retry) === '42501') {
                    throw $retry;
                }
            }

            return 'retry';
        }
    }

    private function sqlState(Throwable $error): string
    {
        if (! $error instanceof PDOException) {
            return '';
        }

        return (string) ($error->errorInfo[0] ?? '');
    }
}
