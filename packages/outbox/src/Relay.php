<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Jobs\OutboxPublishedJob;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Logging\CorrelationContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Per-consumer fenced delivery plus idempotent append into schema integration.
 * A missing integration.appendevt (SQLSTATE 42883) means this database was not provisioned; the local path still runs.
 * 42501 is never swallowed.
 *
 * @phpstan-type OutboxRow object{id: string, name: string, schema_version: int, occurred_at: string, school_id: ?string, actor_type: string, actor_id: ?string, payload: string, attempts: int}
 */
class Relay
{
    public const int CLAIM_TIMEOUT_SECONDS = 300;

    private const string APPEND_ARGS = '?::text, ?::uuid, ?::text, ?::int, ?::text[], ?::jsonb, ?::text, ?::bigint, ?::timestamptz, ?::text, ?::uuid, ?::uuid, ?::boolean';

    /** Legacy callers still bind the 13 arguments ending with explicit platform evidence. */
    public const string APPEND_SQL = 'SELECT integration.appendevt('.self::APPEND_ARGS.') AS created';

    private const string APPEND_WITH_TRACE_SQL = 'SELECT integration.appendevt('.self::APPEND_ARGS.', ?::text) AS created';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly EventRegistry $registry,
        private readonly InboxDeduplicator $inbox,
        private readonly DeadLetter $deadLetters,
        private readonly string $outboxTable = 'carrier_outbox',
        private readonly string $inboxTable = 'carrier_inbox',
        private readonly ?Closure $limits = null,
        private readonly string $deliveryJob = Jobs\DeliveryJob::class,
        private readonly ?CorrelationContext $correlation = null,
    ) {}

    public function sweep(): int
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Sweep запускается после коммита, вне доменной транзакции.');
        }
        $this->publishPending();
        $consumed = 0;
        foreach ($this->localConsumerKeys() as $key) {
            $consumed += $this->consumeLocal($key);
        }
        $this->tenant->runFor(TenantKey::platform(), function (): void {
            $this->deadLetters->alertOverdue($this->limit('outbox_dead_letter_alert_after_minutes', 15, 1440));
        });

        return $consumed;
    }

    /** Claim and apply deliveries for one local consumer. The queue does not retry this. */
    public function consumeLocal(string $consumerKey, int $limit = 20): int
    {
        if ($limit < 1) {
            throw new LogicException('Некорректный размер доставки.');
        }
        $carrierAvailable = true;
        try {
            DB::select('SELECT integration.regconsumer(?)', [$consumerKey]);
        } catch (QueryException $error) {
            $state = (string) ($error->errorInfo[0] ?? '');
            // 42883/3F000: this database has no integration schema. Local delivery still runs. 42501 is a denial.
            if ($state === '42501') {
                return 0;
            }
            if ($state !== '42883' && $state !== '3F000') {
                throw $error;
            }
            $carrierAvailable = false;
        }
        $done = 0;
        $consumer = $this->fenced();
        for ($i = 0; $i < $limit; $i++) {
            $outcome = $consumer->consume(
                consumerKey: $consumerKey,
                known: fn (string $name, int $version): bool => $this->known($name, $version),
                handler: fn (object $row): mixed => $this->runHandler($consumerKey, $row),
            );
            if ($outcome === 'empty') {
                if ($carrierAvailable) {
                    $this->notifyEmptyPoll($consumerKey);
                }
                break;
            }
            $done++;
        }

        return $done;
    }

    private function notifyEmptyPoll(string $consumerKey): void
    {
        try {
            $subscriber = $this->registry->subscriber($consumerKey);
        } catch (CapabilityUnavailable) {
            return;
        }
        $handler = is_array($subscriber) ? $subscriber[0] : $subscriber;
        if ($handler instanceof ObservesEmptyPoll) {
            $handler->afterEmptyPoll();
        }
    }

    /**
     * Append each not-yet-relayed pending row, then mark relayed_at.
     * A crash before the mark retries append; the integration unique key does not create a second delivery.
     */
    public function publishPending(): int
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Публикация в integration идёт вне доменной транзакции.');
        }
        $read = function (): int {
            return $this->publishRows();
        };
        // The platform-owned outbox is a school carrier; its existing exemption applies only in the platform frame.
        // The shared cross-tenant queue stores explicit origin metadata, restored per event below.
        if ($this->outboxTable === 'carrier_outbox') {
            return $read();
        }

        return $this->tenant->runFor(TenantKey::platform(), $read);
    }

    private function publishRows(): int
    {
        return DB::transaction(function (): int {
            $rows = DB::table($this->outboxTable)->whereNull('relayed_at')->whereIn('status', ['pending', 'delivering'])->orderBy('id')->limit(100)->lock('FOR UPDATE SKIP LOCKED')->get();
            $published = 0;
            foreach ($rows as $row) {
                if ($this->outboxTable === 'carrier_outbox') {
                    try {
                        $row->school_id = CarrierScope::schoolId($row);
                    } catch (LogicException $error) {
                        DB::table($this->outboxTable)->where('id', $row->id)->whereNull('relayed_at')->update([
                            'status' => 'dead', 'last_error' => 'origin_scope_unavailable',
                            'claimed_at' => null, 'claimed_by' => null, 'updated_at' => now(),
                        ]);
                        Log::error('domain-event.origin-scope-quarantined', ['event_id' => $row->id, 'reason' => $error->getMessage()]);

                        continue;
                    }
                } elseif (! property_exists($row, 'school_id')) {
                    throw new LogicException('Outbox row has no explicit school/platform scope.');
                }
                if ($this->outboxTable === 'carrier_outbox' && $row->name === 'owner.audit.recorded') {
                    // LocalAuditWriter's synthetic marker has no concrete producer alias. Retain it for
                    // recovery, without authenticating "owner" as this service or blocking real domain facts.
                    // The actual audit remains in this owner's carrier_audit; this is never delivery completion.
                    DB::table($this->outboxTable)->where('id', $row->id)->whereNull('relayed_at')->update([
                        'status' => 'dead', 'last_error' => 'producer_identity_unavailable',
                        'claimed_at' => null, 'claimed_by' => null, 'updated_at' => now(),
                    ]);
                    Log::error('domain-event.producer-quarantined', ['event_id' => $row->id]);

                    continue;
                }
                try {
                    $recipients = $this->registry->definition(name: $row->name, version: (int) $row->schema_version)['subscribers'];
                } catch (LogicException) {
                    $recipients = [];
                }
                if (! $this->appendIntegration($row, $recipients)) {
                    return $published;
                }
                DB::table($this->outboxTable)->where('id', $row->id)->whereNull('relayed_at')->update([
                    'relayed_at' => now(), 'status' => 'pending', 'claimed_at' => null, 'claimed_by' => null, 'updated_at' => now(),
                ]);
                Bus::dispatch(new OutboxPublishedJob(eventId: (string) $row->id));
                $published++;
            }

            return $published;
        });
    }

    /** @param object{id: string, name: string, schema_version: int} $row @param list<string> $recipients */
    private function appendIntegration(object $row, array $recipients): bool
    {
        $literal = '{'.implode(',', array_map(static fn (string $key): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $key).'"', $recipients)).'}';
        $payload = property_exists($row, 'payload') ? $row->payload : '{}';
        if (! is_string($payload)) {
            $payload = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        $field = static fn (object $source, string $name): mixed => property_exists($source, $name) ? $source->{$name} : null;
        $traceparent = OutboxWriter::validTraceparent($field($row, 'traceparent'));
        $bindings = [
            explode('.', (string) $row->name, 2)[0], $row->id, $row->name, (int) $row->schema_version, $literal,
            $payload === '' ? '{}' : $payload, $field($row, 'aggregate_id'), $field($row, 'aggregate_revision'),
            $field($row, 'occurred_at'), $field($row, 'actor_type'), $field($row, 'actor_id'), $field($row, 'school_id'),
            $row->school_id === null,
        ];
        try {
            if ($traceparent === null) {
                DB::selectOne(self::APPEND_SQL, $bindings);
            } else {
                DB::selectOne(self::APPEND_WITH_TRACE_SQL, [...$bindings, $traceparent]);
            }
        } catch (QueryException $error) {
            // Module-test databases are not provisioned and have no integration.appendevt. 42501 is a real denial.
            if (in_array($error->errorInfo[0] ?? '', ['42883', '3F000'], true)) {
                return false;
            }
            throw $error;
        }

        return true;
    }

    /** @return list<string> */
    private function localConsumerKeys(): array
    {
        try {
            $entries = $this->registry->all();
        } catch (CapabilityUnavailable) {
            return [];
        }
        $keys = [];
        foreach ($entries as $entry) {
            foreach ($entry['subscribers'] as $key) {
                try {
                    $this->registry->subscriber($key);
                    $keys[$key] = true;
                } catch (CapabilityUnavailable) {
                    // A subscriber key with no local handler is a remote recipient.
                }
            }
        }

        return array_keys($keys);
    }

    private function known(string $name, int $version): bool
    {
        try {
            $this->registry->definition($name, $version);

            return true;
        } catch (LogicException|CapabilityUnavailable) {
            return false;
        }
    }

    private function runHandler(string $consumerKey, object $row): mixed
    {
        if (! property_exists($row, 'school_id')) {
            throw new LogicException('Delivery has no explicit school/platform scope.');
        }
        $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new LogicException('Payload доставки должен быть объектом.');
        }
        if (! is_string($row->occurred_at ?? null) || $row->occurred_at === '') {
            throw new LogicException('У доставки нет occurred_at.');
        }
        $actorType = is_string($row->actor_type ?? null) && $row->actor_type !== '' ? $row->actor_type : 'system';
        $actorId = $row->actor_id ?? null;
        $correlation = $this->correlation ?? app(CorrelationContext::class);
        $previous = $correlation->snapshot();
        try {
            $correlation->adopt(incomingCorrelationId: null, traceparent: OutboxWriter::validTraceparent($row->traceparent ?? null));
            $event = new EventEnvelopeData(
                eventId: (string) $row->event_id,
                name: (string) $row->name,
                schemaVersion: (int) $row->version,
                occurredAt: new DateTimeImmutable($row->occurred_at),
                schoolId: is_string($row->school_id ?? null) && $row->school_id !== '' ? $row->school_id : null,
                actor: ['type' => $actorType, 'id' => is_string($actorId) && $actorId !== '' ? $actorId : null],
                payload: $payload,
                traceparent: $correlation->traceparent(),
            );
            $callable = $this->registry->subscriber($consumerKey);
            $operation = static fn (): mixed => is_array($callable) && ($callable[0] ?? null) instanceof RecordsIntent
                ? $callable[0]->intent($event) : $callable($event);
            $result = $this->tenant->runFor($event->schoolId === null ? TenantKey::platform() : new TenantKey('school', $event->schoolId), $operation);
            Log::info('domain-event.processed', $event->jsonSerialize() + ['consumer_key' => $consumerKey]);

            return $result;
        } finally {
            $correlation->restore($previous);
        }
    }

    private function fenced(): FencedConsumer
    {
        return new FencedConsumer(
            query: static fn (string $sql, array $bindings): array => DB::select($sql, $bindings),
            transaction: static fn (callable $callback): string => DB::transaction($callback),
        );
    }

    /** Queue wakeups carry the integration lease; stale legacy local claims cannot authorize an effect. */
    public function deliver(string $eventId, string $token, string $consumerKey): void
    {
        $this->fenced()->apply(
            eventId: $eventId,
            token: $token,
            consumerKey: $consumerKey,
            known: fn (string $name, int $version): bool => $this->known($name, $version),
            handler: fn (object $row): mixed => $this->runHandler($consumerKey, $row),
        );
    }

    public function acknowledge(string $eventId, string $token): void
    {
        $this->tenant->runFor(TenantKey::platform(), fn () => DB::transaction(function () use ($eventId, $token): void {
            $row = DB::table($this->outboxTable)->where('id', $eventId)->where('status', 'delivering')
                ->where('claimed_by', $token)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $subscribers = $this->registry->definition(name: $row->name, version: (int) $row->schema_version)['subscribers'];
            $processed = DB::table($this->inboxTable)->where('event_id', $eventId)->whereIn('consumer_key', $subscribers)->count();
            if ($processed !== count($subscribers)) {
                return;
            }
            DB::table($this->outboxTable)->where('id', $eventId)->update([
                'status' => 'delivered', 'delivered_at' => now(), 'claimed_at' => null, 'claimed_by' => null,
                'last_error' => null, 'updated_at' => now(),
            ]);
        }));
    }

    public function fail(string $eventId, string $token, Throwable $error): void
    {
        $this->tenant->runFor(TenantKey::platform(), fn () => DB::transaction(function () use ($eventId, $token, $error): void {
            $row = DB::table($this->outboxTable)->where('id', $eventId)->where('status', 'delivering')
                ->where('claimed_by', $token)->lockForUpdate()->first();
            if ($row !== null) {
                $this->failLocked(row: $row, error: $error::class);
            }
        }));
    }

    private function failLocked(object $row, string $error): void
    {
        $attempts = $row->attempts + 1;
        $dead = $attempts >= $this->limit('outbox_max_attempts', 8, 20);
        $base = min(3600, $this->limit('outbox_backoff_base_seconds', 5, 300) * (2 ** min(max($attempts - 1, 0), 10)));
        $backoff = random_int(max(1, intdiv($base, 2)), $base);
        DB::table($this->outboxTable)->where('id', $row->id)->update([
            'status' => $dead ? 'dead' : 'pending', 'attempts' => $attempts, 'last_error' => $error,
            'next_attempt_at' => now()->addSeconds($backoff), 'claimed_at' => null, 'updated_at' => now(),
        ]);
        Log::warning('domain-event.delivery-failed', ['event_id' => $row->id, 'attempts' => $attempts, 'dead' => $dead, 'error_type' => $error]);
    }

    private function limit(string $key, int $default, int $max): int
    {
        $limits = $this->limits;
        $value = $limits === null ? $default : $limits($key, $default, $max);
        if (! is_int($value) || $value < 1 || $value > $max) {
            throw new LogicException('Некорректная настройка relay.');
        }

        return $value;
    }
}
