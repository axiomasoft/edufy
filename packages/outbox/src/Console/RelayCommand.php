<?php

declare(strict_types=1);

namespace Edufy\Outbox\Console;

use Edufy\Outbox\OutboxRelay;
use Illuminate\Console\Command;

/** Scheduler backstop of the owner's relay (B1.1; replaces Platform's relay:sweep, which relayed only Platform's outbox). */
final class RelayCommand extends Command
{
    protected $signature = 'outbox:relay';

    protected $description = 'Relay one batch of this service\'s outbox (append remote recipients to integration, enqueue local deliveries) and recover expired claims';

    public function handle(OutboxRelay $relay): int
    {
        $this->info('Outbox claimed: '.$relay->sweep());

        return self::SUCCESS;
    }
}
