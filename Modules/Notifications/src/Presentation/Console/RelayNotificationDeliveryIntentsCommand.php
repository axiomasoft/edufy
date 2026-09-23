<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Illuminate\Console\Command;
use Notifications\Contracts\NotificationBus;

final class RelayNotificationDeliveryIntentsCommand extends Command
{
    protected $signature = 'notifications:relay-delivery-intents {--limit=100}';

    protected $description = 'Доставить поставленные notification intents после коммита.';

    public function handle(NotificationBus $notifications): int
    {
        $count = $notifications->sweepDigestIntents(limit: (int) $this->option('limit'));
        $this->info("Relayed {$count} notification delivery intent(s).");

        return self::SUCCESS;
    }
}
