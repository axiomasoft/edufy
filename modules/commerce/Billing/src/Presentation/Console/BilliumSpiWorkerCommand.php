<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Illuminate\Console\Command;

final class BilliumSpiWorkerCommand extends Command
{
    protected $signature = 'billing:billium-spi-worker
        {--seller=* : Seller refs to poll (defaults to configured billium_rust.default_seller_ref)}
        {--once : Execute a single poll cycle and exit}
        {--max= : Maximum Host SPI tasks per lease (default 16)}
        {--lease-ttl= : Host SPI lease TTL in seconds (default 30)}
        {--sleep-ms= : Idle sleep duration between cycles in milliseconds}
        {--reconcile : Also reconcile stuck bil_acquisitions sagas before polling}';

    protected $description = 'Pull and execute Billium-Rust Host SPI tasks (dispatch_payment, render_document, fiscalize) outside PHP-FPM';

    public function handle(
        PullHostSpiWorker $worker,
        AcquisitionSagaReconciler $reconciler,
        EdufyBilliumRustConfig $config,
    ): int {
        $sellers = array_values(array_filter(
            array_map('strval', (array) $this->option('seller')),
            static fn (string $value): bool => $value !== '',
        ));
        if ($sellers === []) {
            $sellers = [$config->defaultSellerRef];
        }

        $maxOption = $this->option('max');
        $ttlOption = $this->option('lease-ttl');
        $sleepOption = $this->option('sleep-ms');

        $maxTasks = $maxOption !== null ? max(1, (int) $maxOption) : $config->spiMaxTasks;
        $leaseTtl = $ttlOption !== null ? max(1, (int) $ttlOption) : $config->spiLeaseTtlSeconds;
        $sleepMs = $sleepOption !== null ? max(10, (int) $sleepOption) : $config->spiSleepMs;
        $once = (bool) $this->option('once');
        $runReconcile = (bool) $this->option('reconcile');

        do {
            $totalLeased = 0;
            foreach ($sellers as $sellerRef) {
                if ($runReconcile) {
                    $reconcileStats = $reconciler->reconcilePending($sellerRef);
                    $this->line(sprintf(
                        '[%s] reconcile: advanced=%d compensated=%d still_unknown=%d',
                        $sellerRef,
                        $reconcileStats['advanced'],
                        $reconcileStats['compensated'],
                        $reconcileStats['still_unknown'],
                    ));
                }

                $stats = $worker->pollOnce($sellerRef, maxTasks: $maxTasks, leaseTtlSeconds: $leaseTtl);
                $totalLeased += $stats['leased'];
                $this->line(sprintf(
                    '[%s] spi: leased=%d completed=%d blocked_outgoing=%d parked_stale_epoch=%d lease_lost=%d failed=%d',
                    $sellerRef,
                    $stats['leased'],
                    $stats['completed'],
                    $stats['blocked_outgoing'],
                    $stats['parked_stale_epoch'],
                    $stats['lease_lost'],
                    $stats['failed'],
                ));
            }

            if ($once) {
                break;
            }
            if ($totalLeased === 0) {
                usleep($sleepMs * 1000);
            }
        } while (true);

        return self::SUCCESS;
    }
}
