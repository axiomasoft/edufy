<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Closure;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Outbox\Jobs\OutboxPublishedJob;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Local claim/delivery plus idempotent append into schema integration.
 * A missing integration.appendevt (SQLSTATE 42883) means this database was not provisioned; the local path still runs.
 * 42501 is never swallowed.
 *
 * @phpstan-type OutboxRow object{id: string, name: string, schema_version: int, occurred_at: string, school_id: ?string, actor_type: string, actor_id: ?string, payload: string, attempts: int}
 */
class Relay
{
    public const CLAIM_TIMEOUT_SECONDS = 300;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly EventRegistry $registry,
        private readonly InboxDeduplicator $inbox,
        private readonly DeadLetter $deadLetters,
        private readonly string $outboxTable = 'carrier_outbox',
        private readonly string $inboxTable = 'carrier_inbox',
        private readonly ?Closure $limits = null,
        private readonly string $deliveryJob = Jobs\DeliveryJob::class,
    ) {}

    public function sweep(): int
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Sweep запускается после коммита, вне доменной транзакции.');
        }
        $this->publishPending();

        /** @var int $claimed */
        $claimed = $this->tenant->runPlatform(function (): int {
            $size = $this->limit('outbox_relay_batch_size', 100, 1000);
            DB::transaction(function () use ($size): void {
                $stale = DB::table($this->outboxTable)->where('status', 'delivering')
                    ->where('claimed_at', '<=', now()->subSeconds(self::CLAIM_TIMEOUT_SECONDS))
                    ->orderBy('claimed_at')->orderBy('id')->limit($size)->lock('FOR UPDATE SKIP LOCKED')->get();
                foreach ($stale as $row) {
                    $this->failLocked(row: $row, error: 'claim-expired');
                }
            });
            $token = (string) Str::uuid7();
            $rows = DB::transaction(function () use ($size, $token): array {
                $rows = DB::table($this->outboxTable)->where('status', 'pending')->where('next_attempt_at', '<=', now())
                    ->orderBy('next_attempt_at')->orderBy('id')->limit($size)->lock('FOR UPDATE SKIP LOCKED')->get();
                foreach ($rows as $row) {
                    DB::table($this->outboxTable)->where('id', $row->id)->update([
                        'status' => 'delivering', 'claimed_at' => now(), 'claimed_by' => $token, 'updated_at' => now(),
                    ]);
                }

                return $rows->all();
            });
            foreach ($rows as $row) {
                try {
                    $subscribers = $this->registry->definition(name: $row->name, version: (int) $row->schema_version)['subscribers'];
                    foreach ($subscribers as $key) {
                        $jobClass = $this->deliveryJob;
                        Bus::dispatch((new $jobClass(eventId: $row->id, claimToken: $token, consumerKey: $key))->afterCommit());
                    }
                    $this->acknowledge(eventId: $row->id, token: $token);
                } catch (Throwable $error) {
                    $this->fail(eventId: $row->id, token: $token, error: $error);
                }
            }
            $this->deadLetters->alertOverdue($this->limit('outbox_dead_letter_alert_after_minutes', 15, 1440));

            return count($rows);
        });

        return $claimed;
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
        // The shared carrier table has no school_id column, so the generic guard does not treat it as one.
        if ($this->outboxTable === 'carrier_outbox') {
            return $read();
        }

        return $this->tenant->runPlatform($read);
    }

    private function publishRows(): int
    {
        $rows = DB::table($this->outboxTable)->where('status', 'pending')->whereNull('relayed_at')->orderBy('id')->limit(100)->get();
        $published = 0;
        foreach ($rows as $row) {
            try {
                $recipients = $this->registry->definition(name: $row->name, version: (int) $row->schema_version)['subscribers'];
            } catch (LogicException) {
                $recipients = [];
            }
            if (! $this->appendIntegration($row, $recipients)) {
                return $published;
            }
            DB::table($this->outboxTable)->where('id', $row->id)->whereNull('relayed_at')->update([
                'relayed_at' => now(), 'updated_at' => now(),
            ]);
            Bus::dispatch(new OutboxPublishedJob(eventId: (string) $row->id));
            $published++;
        }

        return $published;
    }

    /** @param object{id: string, name: string, schema_version: int} $row @param list<string> $recipients */
    private function appendIntegration(object $row, array $recipients): bool
    {
        $literal = '{'.implode(',', array_map(static fn (string $key): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $key).'"', $recipients)).'}';
        try {
            DB::selectOne(
                'SELECT integration.appendevt(?::text, ?::uuid, ?::text, ?::int, ?::text[]) AS created',
                [explode('.', (string) $row->name, 2)[0], $row->id, $row->name, (int) $row->schema_version, $literal],
            );
        } catch (QueryException $error) {
            // Module-test databases are not provisioned and have no integration.appendevt. 42501 is a real denial.
            if (($error->errorInfo[0] ?? '') === '42883') {
                return false;
            }
            throw $error;
        }

        return true;
    }

    public function deliver(string $eventId, string $token, string $consumerKey): void
    {
        $row = $this->tenant->runPlatform(fn () => DB::table($this->outboxTable)->where('id', $eventId)
            ->whereIn('status', ['delivering', 'pending', 'dead'])->where('claimed_by', $token)->first());
        if ($row === null) {
            return;
        }
        $entry = $this->registry->definition(name: $row->name, version: (int) $row->schema_version);
        if (! in_array($consumerKey, $entry['subscribers'], true)) {
            throw new LogicException('Job не соответствует подписчикам события.');
        }
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
        $event = new EventEnvelopeData(
            eventId: $row->id, name: $row->name, schemaVersion: (int) $row->schema_version,
            occurredAt: new DateTimeImmutable($row->occurred_at), schoolId: $row->school_id,
            actor: ['type' => $row->actor_type, 'id' => $row->actor_id],
            payload: $payload,
        );
        $operation = function () use ($event, $consumerKey): void {
            $this->inbox->process(event: $event, consumerKey: $consumerKey, handler: $this->registry->subscriber($consumerKey));
            Log::info('domain-event.processed', $event->jsonSerialize() + ['consumer_key' => $consumerKey]);
        };
        if ($event->schoolId === null) {
            $this->tenant->runPlatform($operation);
        } else {
            $this->tenant->runForSchool(schoolId: $event->schoolId, operation: $operation);
        }
        $this->acknowledge(eventId: $eventId, token: $token);
    }

    public function acknowledge(string $eventId, string $token): void
    {
        $this->tenant->runPlatform(fn () => DB::transaction(function () use ($eventId, $token): void {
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
        $this->tenant->runPlatform(fn () => DB::transaction(function () use ($eventId, $token, $error): void {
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
        $backoff = min(3600, $this->limit('outbox_backoff_base_seconds', 5, 300) * 2 ** ($attempts - 1));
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
