<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeCodec;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Outbox\Integration\IntegrationClient;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Owner-local relay (B1.1, moved from the Platform module, Infrastructure/Outbox). The only owner of attempts/backoff of the owner
 * outbox; a CAS on the claim token fences late acks and old jobs. Per claimed event:
 *   1. remote recipients (subscribers without a local handler) — the E1 envelope is appended to `integration` through
 *      int_append (idempotent on (producer, event_id): a crash between append and the mark repeats the append and
 *      creates no second delivery), then the owner outbox is marked (appended_at, pinned catalog_version);
 *   2. local subscribers — one DomainEventDeliveryJob each on the owner's own queue (owner-local inbox dedup);
 *   3. the row is `delivered` once it is appended (when it has remote recipients) and every local inbox row exists.
 * Durable publication only: consumer effects are B1.2/B5.1.
 *
 * @phpstan-type OutboxRow object{id: string, name: string, schema_version: int, occurred_at: string, school_id: ?string, actor_type: string, actor_id: ?string, payload: string, attempts: int, appended_at: ?string}
 */
final readonly class OutboxRelay
{
    public function __construct(
        private TenantContext $tenant,
        private EventRegistry $registry,
        private InboxDeduplicator $inbox,
        private DeadLetterStore $deadLetters,
        private IntegrationClient $integration,
        private ServiceIdentity $service,
        private OutboxSettings $settings,
    ) {}

    public function sweep(): int
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Sweep запускается после коммита, вне доменной транзакции.');
        }

        /** @var int $claimed */
        $claimed = $this->tenant->runPlatform(function (): int {
            $size = $this->settings->batchSize;
            DB::transaction(function () use ($size): void {
                $stale = DB::table('domain_event_outbox')->where('status', 'delivering')
                    ->where('claimed_at', '<=', now()->subSeconds($this->settings->claimTimeoutSeconds))
                    ->orderBy('claimed_at')->orderBy('id')->limit($size)->lock('FOR UPDATE SKIP LOCKED')->get();
                /** @var OutboxRow $row */
                foreach ($stale as $row) {
                    $this->failLocked(row: $row, error: 'claim-expired');
                }
            });
            $token = (string) Str::uuid7();
            $rows = DB::transaction(/** @return list<OutboxRow> */ function () use ($size, $token): array {
                $rows = DB::table('domain_event_outbox')->where('status', 'pending')->where('next_attempt_at', '<=', now())
                    ->orderBy('next_attempt_at')->orderBy('id')->limit($size)->lock('FOR UPDATE SKIP LOCKED')->get();
                /** @var OutboxRow $row */
                foreach ($rows as $row) {
                    DB::table('domain_event_outbox')->where('id', $row->id)->update([
                        'status' => 'delivering', 'claimed_at' => now(), 'claimed_by' => $token, 'updated_at' => now(),
                    ]);
                }

                /** @var list<OutboxRow> $result */
                $result = $rows->all();

                return $result;
            });
            foreach ($rows as $row) {
                try {
                    $entry = $this->registry->definition(name: $row->name, version: $row->schema_version);
                    if (($entry['remote_subscribers'] ?? []) !== [] && $row->appended_at === null) {
                        $version = $this->integration->append(envelope: EventEnvelopeCodec::encode($this->envelope($row), $this->service->id), schoolId: $row->school_id);
                        $this->markAppended(eventId: $row->id, token: $token, catalogVersion: $version);
                    }
                    foreach ($entry['subscribers'] as $key) {
                        Bus::dispatch((new DomainEventDeliveryJob(eventId: $row->id, claimToken: $token, consumerKey: $key))->afterCommit());
                    }
                    $this->acknowledge(eventId: $row->id, token: $token);
                } catch (Throwable $error) {
                    $this->fail(eventId: $row->id, token: $token, error: $error);
                }
            }
            $this->deadLetters->alertOverdue($this->settings->deadLetterAlertAfterMinutes);

            return count($rows);
        });

        return $claimed;
    }

    public function deliver(string $eventId, string $token, string $consumerKey): void
    {
        /** @var OutboxRow|null $row */
        $row = $this->tenant->runPlatform(fn () => DB::table('domain_event_outbox')->where('id', $eventId)
            ->whereIn('status', ['delivering', 'pending', 'dead'])->where('claimed_by', $token)->first());
        if ($row === null) {
            return;
        }
        $entry = $this->registry->definition(name: $row->name, version: $row->schema_version);
        if (! in_array($consumerKey, $entry['subscribers'], true)) {
            throw new LogicException('Job не соответствует локальным подписчикам события.');
        }
        $event = $this->envelope($row);
        $operation = function () use ($event, $consumerKey): void {
            $this->inbox->process(event: $event, consumerKey: $consumerKey, handler: $this->registry->subscriber($consumerKey));
            // Логи получают только очищенный конверт. Текст исключений обработчика не сохраняется.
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
            /** @var OutboxRow|null $row */
            $row = DB::table('domain_event_outbox')->where('id', $eventId)->where('status', 'delivering')
                ->where('claimed_by', $token)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $entry = $this->registry->definition(name: $row->name, version: $row->schema_version);
            if (($entry['remote_subscribers'] ?? []) !== [] && $row->appended_at === null) {
                return;
            }
            $subscribers = $entry['subscribers'];
            $processed = $subscribers === [] ? 0 : DB::table('domain_event_inbox')->where('event_id', $eventId)->whereIn('consumer_key', $subscribers)->count();
            if ($processed !== count($subscribers)) {
                return;
            }
            DB::table('domain_event_outbox')->where('id', $eventId)->update([
                'status' => 'delivered', 'delivered_at' => now(), 'claimed_at' => null, 'claimed_by' => null,
                'last_error' => null, 'updated_at' => now(),
            ]);
        }));
    }

    public function fail(string $eventId, string $token, Throwable $error): void
    {
        $this->tenant->runPlatform(fn () => DB::transaction(function () use ($eventId, $token, $error): void {
            /** @var OutboxRow|null $row */
            $row = DB::table('domain_event_outbox')->where('id', $eventId)->where('status', 'delivering')
                ->where('claimed_by', $token)->lockForUpdate()->first();
            if ($row !== null) {
                $this->failLocked(row: $row, error: $error::class);
            }
        }));
    }

    /** Marks the owner outbox after a successful append (CAS on the claim token; a lost mark only repeats the append). */
    private function markAppended(string $eventId, string $token, int $catalogVersion): void
    {
        DB::table('domain_event_outbox')->where('id', $eventId)->where('status', 'delivering')->where('claimed_by', $token)
            ->update(['appended_at' => now(), 'catalog_version' => $catalogVersion, 'updated_at' => now()]);
    }

    /** @param OutboxRow $row */
    private function failLocked(object $row, string $error): void
    {
        $attempts = $row->attempts + 1;
        $dead = $attempts >= $this->settings->maxAttempts;
        $backoff = min(3600, $this->settings->backoffBaseSeconds * 2 ** ($attempts - 1));
        DB::table('domain_event_outbox')->where('id', $row->id)->update([
            'status' => $dead ? 'dead' : 'pending', 'attempts' => $attempts, 'last_error' => $error,
            'next_attempt_at' => now()->addSeconds($backoff), 'claimed_at' => null, 'updated_at' => now(),
        ]);
        Log::warning('domain-event.delivery-failed', ['event_id' => $row->id, 'attempts' => $attempts, 'dead' => $dead, 'error_type' => $error]);
    }

    /** @param OutboxRow $row */
    private function envelope(object $row): EventEnvelopeData
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);

        return new EventEnvelopeData(
            eventId: $row->id, name: $row->name, schemaVersion: (int) $row->schema_version,
            occurredAt: new DateTimeImmutable($row->occurred_at), schoolId: $row->school_id,
            actor: ['type' => $row->actor_type, 'id' => $row->actor_id],
            payload: $payload,
        );
    }
}
