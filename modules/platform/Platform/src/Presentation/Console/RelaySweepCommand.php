<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Infrastructure\Composition\OwnerAdmission;
use Platform\Infrastructure\Lifecycle\CarrierReconciler;
use Platform\Infrastructure\Lifecycle\SchedulerLease;
use Platform\Infrastructure\Outbox\OutboxRelay;

final class RelaySweepCommand extends Command
{
    protected $signature = 'relay:sweep';

    protected $description = 'Доставить пачку доменных событий и восстановить просроченные claims';

    public function handle(OutboxRelay|false|null $relay = null, SchedulerLease|false|null $lease = null, CarrierReconciler|false|null $carriers = null): int
    {
        OwnerAdmission::require('platform.console.relaysweepcommand');
        $lease = OwnerAdmission::resolve($lease, SchedulerLease::class);
        if (! $lease->tryAcquire('relay-sweep')) {
            $this->line('blocked');

            return self::FAILURE;
        }
        try {
            OwnerAdmission::resolve($carriers, CarrierReconciler::class)->assertReady();
            $relay = OwnerAdmission::resolve($relay, OutboxRelay::class);
            $this->info('Outbox claimed: '.$relay->sweep());
        } finally {
            $lease->release('relay-sweep');
        }

        return self::SUCCESS;
    }
}
