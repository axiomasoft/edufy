<?php

declare(strict_types=1);

use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Contracts\AccountReader;
use Identity\Contracts\SchoolMembershipReader;
use Journal\Contracts\ParentVisibility;
use Notifications\Application\Notify;
use Notifications\Application\RecipientSettings;
use Notifications\Application\ResolvePreferences;
use Notifications\Contracts\ChannelDriver;
use Notifications\Contracts\NotificationChannel;
use Notifications\Contracts\NotificationDeliveryData;
use Notifications\Contracts\NotificationProducer;
use Notifications\Infrastructure\Policy\ChannelAllowlist;
use Platform\Contracts\SettingsPort;
use Tests\Support\ReadOnlySettings;

function notificationSettings(array $allowlist, string $digestMode): SettingsPort
{
    return new class($allowlist, $digestMode) extends ReadOnlySettings
    {
        public function __construct(private array $allowlist, private string $digestMode) {}

        public function resolve(string $key, array $scopeIds = []): mixed
        {
            return match ($key) {
                'ntf.channel_allowlist' => $this->allowlist,
                'ntf.digest_mode' => $this->digestMode,
                default => throw new InvalidArgumentException("Unexpected setting {$key}."),
            };
        }
    };
}

function notificationAudit(): AuditPort
{
    return new class implements AuditPort
    {
        /** @var list<AuditRecord> */
        public array $records = [];

        public function write(AuditRecord $record): AuditKey
        {
            $this->records[] = $record;

            return new AuditKey(id: count($this->records), createdAt: now()->toDateTimeImmutable());
        }

        public function sensitiveRead(AuditRecord $record, callable $read): mixed
        {
            $this->write(record: $record);

            return $read();
        }

        public function find(AuditKey $key): ?AuditRecord
        {
            return $this->records[$key->id - 1] ?? null;
        }
    };
}

function notificationDriver(NotificationChannel $channel, array &$delivered): ChannelDriver
{
    return new class($channel, $delivered) implements ChannelDriver
    {
        /** @var list<string> */
        private array $delivered;

        public function __construct(private NotificationChannel $channel, array &$delivered)
        {
            $this->delivered = &$delivered;
        }

        public function channel(): NotificationChannel
        {
            return $this->channel;
        }

        public function deliver(NotificationDeliveryData $delivery): string
        {
            $this->delivered[] = $this->channel->value;

            return 'ack:'.$delivery->deliveryKey;
        }
    };
}

/** @param array<string, ChannelDriver> $drivers */
function notificationAction(TenantContext $tenant, SettingsPort $settings, AuditPort $audit, array $drivers, string $producerModule = 'journal'): Notify
{
    return new Notify(
        producer: new class($producerModule) implements NotificationProducer
        {
            public function __construct(private string $producerModule) {}

            public function module(): string
            {
                return $this->producerModule;
            }
        },
        preferences: new ResolvePreferences,
        allowlist: new ChannelAllowlist(settings: $settings),
        tenant: $tenant,
        audit: $audit,
        visibility: new class implements ParentVisibility
        {
            public function marks(array $markIds, string $parentId, DateTimeImmutable $at): array
            {
                return array_fill_keys($markIds, true);
            }

            public function behavior(array $noteIds, string $parentId, DateTimeImmutable $at): array
            {
                return array_fill_keys($noteIds, true);
            }
        },
        drivers: $drivers,
        accounts: app(AccountReader::class),
        recipientSettings: new RecipientSettings(settings: $settings, tenant: $tenant, memberships: app(SchoolMembershipReader::class)),
    );
}
