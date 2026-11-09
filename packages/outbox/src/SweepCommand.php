<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Illuminate\Console\Command;

final class SweepCommand extends Command
{
    protected $signature = 'edufy:outbox:sweep';

    protected $description = 'Append due local outbox rows, then take one pass of local delivery leases';

    public function handle(Relay $relay): int
    {
        $this->info('Outbox published: '.$relay->publishPending().'; claimed: '.$relay->sweep());

        return self::SUCCESS;
    }
}
