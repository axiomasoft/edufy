<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Infrastructure\Outbox\OutboxRelay;

final class RelaySweepCommand extends Command
{
    protected $signature = 'relay:sweep';

    protected $description = 'Доставить пачку доменных событий и восстановить просроченные claims';

    public function handle(OutboxRelay|false|null $relay = null): int
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.console.relaysweepcommand');
        $relay = \Platform\Infrastructure\Composition\OwnerAdmission::resolve($relay, \Platform\Infrastructure\Outbox\OutboxRelay::class);
        $this->info('Outbox claimed: '.$relay->sweep());

        return self::SUCCESS;
    }
}
