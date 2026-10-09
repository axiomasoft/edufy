<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\SetDefinition;
use Throwable;

/**
 * Единственный владелец attempts/backoff. CAS по token ограждает поздние ack и старые jobs.
 *
 * @phpstan-type OutboxRow object{id: string, name: string, schema_version: int, occurred_at: string, school_id: ?string, actor_type: string, actor_id: ?string, payload: string, attempts: int}
 */
final readonly class OutboxRelay
{
    public const CLAIM_TIMEOUT_SECONDS = 300;

    public function __construct(
        private TenantContext $tenant,
        private SettingsPort $settings,
        private EventRegistry $registry,
        private InboxDeduplicator $inbox,
        private DeadLetterStore $deadLetters,
    ) {}

    public function sweep(): int
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Sweep запускается после коммита, вне доменной транзакции.');
        }

        /** @var int $claimed */
        $claimed = $this->tenant->runPlatform(function (): int {
            $size = $this->setting(key: 'outbox_relay_batch_size', default: 100, max: 1000);
            DB::transaction(function () use ($size): void {
                $stale = DB::table('domain_event_outbox')->where('status', 'delivering')
                    ->where('claimed_at', '<=', now()->subSeconds(self::CLAIM_TIMEOUT_SECONDS))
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
                    $subscribers = $this->registry->definition(name: $row->name, version: $row->schema_version)['subscribers'];
                    foreach ($subscribers as $key) {
                        Bus::dispatch((new DomainEventDeliveryJob(eventId: $row->id, claimToken: $token, consumerKey: $key))->afterCommit());
                    }
                    $this->acknowledge(eventId: $row->id, token: $token);
                } catch (Throwable $error) {
                    $this->fail(eventId: $row->id, token: $token, error: $error);
                }
            }
            $this->deadLetters->alertOverdue($this->setting(key: 'outbox_dead_letter_alert_after_minutes', default: 15, max: 1440));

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
            throw new LogicException('Job не соответствует подписчикам события.');
        }
        /** @var array<string, mixed> $payload */
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $event = new EventEnvelopeData(
            eventId: $row->id, name: $row->name, schemaVersion: $row->schema_version,
            occurredAt: new DateTimeImmutable($row->occurred_at), schoolId: $row->school_id,
            actor: ['type' => $row->actor_type, 'id' => $row->actor_id],
            payload: $payload,
        );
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
            $subscribers = $this->registry->definition(name: $row->name, version: $row->schema_version)['subscribers'];
            $processed = DB::table('domain_event_inbox')->where('event_id', $eventId)->whereIn('consumer_key', $subscribers)->count();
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

    /** @param OutboxRow $row */
    private function failLocked(object $row, string $error): void
    {
        $attempts = $row->attempts + 1;
        $dead = $attempts >= $this->setting(key: 'outbox_max_attempts', default: 8, max: 20);
        $backoff = min(3600, $this->setting(key: 'outbox_backoff_base_seconds', default: 5, max: 300) * 2 ** ($attempts - 1));
        DB::table('domain_event_outbox')->where('id', $row->id)->update([
            'status' => $dead ? 'dead' : 'pending', 'attempts' => $attempts, 'last_error' => $error,
            'next_attempt_at' => now()->addSeconds($backoff), 'claimed_at' => null, 'updated_at' => now(),
        ]);
        Log::warning('domain-event.delivery-failed', ['event_id' => $row->id, 'attempts' => $attempts, 'dead' => $dead, 'error_type' => $error]);
    }

    private function setting(string $key, int $default, int $max): int
    {
        // P1.6 ещё не исполнил seed. Канонные defaults работают и до появления set_definitions.
        $fullKey = 'platform.'.$key;
        $value = SetDefinition::query()->where('key', $fullKey)->where('is_active', true)->exists()
            ? $this->settings->resolve($fullKey) : $default;
        if (! is_int($value) || $value < 1 || $value > $max) {
            throw new LogicException('Некорректная настройка relay.');
        }

        return $value;
    }
}
