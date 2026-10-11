<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Outbox;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Outbox\DeadLetter;
use Edufy\Outbox\InboxDeduplicator as CarrierInbox;
use Edufy\Outbox\Relay;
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
}
