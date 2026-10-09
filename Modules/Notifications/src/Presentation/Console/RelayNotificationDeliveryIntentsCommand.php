<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Illuminate\Console\Command;
use Notifications\Contracts\NotificationBus;

final class RelayNotificationDeliveryIntentsCommand extends Command
{
    protected $signature = 'notifications:relay-delivery-intents {--limit=100}';

    protected $description = 'Доставить поставленные notification intents после коммита.';

    public function handle(NotificationBus|false|null $notifications = null): int
    {
        NotificationsAdmission::require('notifications.digest.relay');
        $count = NotificationsAdmission::resolve($notifications, \Notifications\Contracts\NotificationBus::class)->sweepDigestIntents(limit: (int) $this->option('limit'));
        $this->info("Relayed {$count} notification delivery intent(s).");

        return self::SUCCESS;
    }
}
