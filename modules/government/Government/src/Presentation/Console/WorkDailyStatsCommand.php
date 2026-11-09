<?php

declare(strict_types=1);

namespace Government\Presentation\Console;

use Government\Domain\Showcase\Jobs\DailyGenerationLeaseLost;
use Government\Domain\Showcase\Jobs\RebuildMinistryStatsDailyJob;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;

final class WorkDailyStatsCommand extends Command
{
    protected $signature = 'government:daily-stats:work {--once : Claim at most one school/day step and exit}';

    protected $description = 'Poll persisted daily requests with lease fencing and bounded school/day checkpoints.';

    public function handle(RebuildMinistryStatsDailyJob $worker): int
    {
        do {
            try {
                $written = $worker->workNext();
                $this->info($written === null ? 'Daily stats: idle.' : "Daily stats: {$written} row(s) committed.");
            } catch (DailyGenerationLeaseLost $e) {
                $this->error($e->getMessage());
                if ($this->option('once')) {
                    return self::FAILURE;
                }
            } catch (Throwable $e) {
                report($e);
                $this->error($e->getMessage());
                if ($this->option('once')) {
                    return self::FAILURE;
                }
            }
            if ($this->option('once')) {
                return self::SUCCESS;
            }
            Sleep::for(3)->seconds();
        } while (true);
    }
}
