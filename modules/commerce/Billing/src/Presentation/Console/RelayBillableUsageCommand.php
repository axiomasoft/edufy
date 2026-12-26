<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\Tariffler\Alerts\QuotaThresholdAlertService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Tariffler\Quotas\Contracts\BillableFeed;
use Throwable;

final class RelayBillableUsageCommand extends Command
{
    protected $signature = 'billing:relay-billable-usage';

    protected $description = 'Retry closed source windows until their Billium period receipt is durable';

    public function handle(BillableFeed $feed, QuotaThresholdAlertService $alerts): int
    {
        $after = null;
        $status = self::SUCCESS;
        $space = config('tariffler.space_id');
        while ($windows = $feed->listWindows($space, $after)) {
            foreach ($windows as $window) {
                $after = $window->id;
                $alerts->observeWindow($space, $window->id);
                $rows = DB::connection('commerce')->table('trf_manifest_deliveries')->where(['space_id' => $space, 'manifest_id' => $window->id]);
                $generations = (clone $rows)->where('destination', 'like', 'ai.close.%')->pluck('destination')
                    ->map(static fn ($key) => (int) substr($key, strlen('ai.close.')))->sort();
                foreach ($generations as $generation) {
                    if ((clone $rows)->where('destination', 'billium.period.'.$generation)->exists()) {
                        continue;
                    }
                    try {
                        if (! SealQuotaWindowCommand::process($window, $generation)) {
                            break;
                        }
                    } catch (Throwable $error) {
                        report($error);
                        $this->error("Window {$window->id} generation {$generation}: ".$error->getMessage());
                        $status = self::FAILURE;
                        break;
                    }
                }
            }
        }

        return $status;
    }
}
