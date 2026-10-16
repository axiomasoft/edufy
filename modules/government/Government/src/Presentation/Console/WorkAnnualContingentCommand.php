<?php

declare(strict_types=1);

namespace Government\Presentation\Console;

use Government\Domain\Reporting\Jobs\BuildAnnualContingentSnapshotJob;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;

final class WorkAnnualContingentCommand extends Command
{
    protected $signature = 'government:annual-contingent:work {--once : Advance at most one school checkpoint and exit}';

    protected $description = 'Poll persisted annual intents using bounded schools and live generation fences.';

    public function handle(BuildAnnualContingentSnapshotJob $worker): int
    {
        do {
            try {
                $written = $worker->workNext();
                $this->info($written === null ? 'Annual contingent: idle.' : "Annual contingent: {$written} school(s) committed.");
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
