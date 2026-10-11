<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\DeadLetter;
use Edufy\Outbox\InboxDeduplicator as CarrierInbox;
use Edufy\Outbox\Relay;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Platform\Contracts\SettingsPort;
use Platform\Domain\Models\SetDefinition;

final class OutboxRelay extends Relay
{
    public function __construct(
        TenantContext $tenant,
        SettingsPort $settings,
        EventRegistry $registry,
        CarrierInbox $inbox,
        DeadLetter $deadLetters,
    ) {
        parent::__construct(
            tenant: $tenant,
            registry: $registry,
            inbox: $inbox,
            deadLetters: $deadLetters,
            outboxTable: 'domain_event_outbox',
            inboxTable: 'domain_event_inbox',
            limits: static function (string $key, int $default, int $max) use ($settings): int {
                $fullKey = 'platform.'.$key;
                $value = SetDefinition::query()->where('key', $fullKey)->where('is_active', true)->exists()
                    ? $settings->resolve($fullKey) : $default;

                return is_int($value) ? $value : $default;
            },
            deliveryJob: DomainEventDeliveryJob::class,
        );
    }

    /**
     * Platform keeps a local claim on domain_event_outbox. integration.claimdelivery is absent in this service database.
     */
    public function sweep(): int
    {
        if (DB::connection()->transactionLevel() !== 0) {
            throw new LogicException('Sweep запускается после коммита, вне доменной транзакции.');
        }
        $this->publishPending();

        return app(TenantContext::class)->runFor(TenantKey::platform(), function (): int {
            $size = 100;
            DB::transaction(function () use ($size): void {
                $stale = DB::table('domain_event_outbox')->where('status', 'delivering')
                    ->where('claimed_at', '<=', now()->subSeconds(self::CLAIM_TIMEOUT_SECONDS))
                    ->orderBy('claimed_at')->orderBy('id')->limit($size)->lock('FOR UPDATE SKIP LOCKED')->get();
                foreach ($stale as $row) {
                    $this->fail(eventId: (string) $row->id, token: (string) $row->claimed_by, error: new LogicException('claim-expired'));
                }
            });
            $token = (string) Str::uuid7();
            $rows = DB::transaction(function () use ($size, $token): array {
                $due = DB::table('domain_event_outbox')->where('status', 'pending')->where('next_attempt_at', '<=', now())
                    ->orderBy('next_attempt_at')->orderBy('id')->limit($size)->lock('FOR UPDATE SKIP LOCKED')->get();
                foreach ($due as $row) {
                    DB::table('domain_event_outbox')->where('id', $row->id)->update([
                        'status' => 'delivering', 'claimed_at' => now(), 'claimed_by' => $token, 'updated_at' => now(),
                    ]);
                }

                return $due->all();
            });
            $registry = app(EventRegistry::class);
            foreach ($rows as $row) {
                try {
                    $subscribers = $registry->definition(name: $row->name, version: (int) $row->schema_version)['subscribers'];
                    foreach ($subscribers as $key) {
                        Bus::dispatch((new DomainEventDeliveryJob(eventId: (string) $row->id, claimToken: $token, consumerKey: (string) $key))->afterCommit());
                    }
                    $this->acknowledge(eventId: (string) $row->id, token: $token);
                } catch (\Throwable $error) {
                    $this->fail(eventId: (string) $row->id, token: $token, error: $error);
                }
            }
            app(DeadLetter::class)->alertOverdue(15);

            return count($rows);
        });
    }
}
