<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Infrastructure\Composition\OwnerAdmission;
use Platform\Infrastructure\Outbox\OutboxRelay;

final class RelaySweepCommand extends Command
{
    protected $signature = 'relay:sweep';

    protected $description = 'Доставить пачку доменных событий и восстановить просроченные claims';

    public function handle(OutboxRelay|false|null $relay = null): int
    {
        OwnerAdmission::require('platform.console.relaysweepcommand');
        $relay = OwnerAdmission::resolve($relay, OutboxRelay::class);
        $this->info('Outbox claimed: '.$relay->sweep());

        return self::SUCCESS;
    }
}
