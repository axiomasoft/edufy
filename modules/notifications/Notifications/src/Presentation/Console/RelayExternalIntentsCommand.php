<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Illuminate\Console\Command;
use Notifications\Application\Delivery\ExternalIntentMachine;

final class RelayExternalIntentsCommand extends Command
{
    protected $signature = 'notifications:relay-external-intents {--limit=100}';

    protected $description = 'Сверить внешние intent: новая отправка или status уже отправленного ключа.';

    public function handle(ExternalIntentMachine $intents): int
    {
        $count = $intents->relay(limit: (int) $this->option('limit'));
        $this->info("Relayed {$count} external notification intent(s).");

        return self::SUCCESS;
    }
}
