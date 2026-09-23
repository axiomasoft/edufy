<?php

declare(strict_types=1);

namespace Analytics\Presentation\Console;

use Analytics\Application\Daily\IncrementalWindow;
use Analytics\Application\Daily\SchoolAnalyticsJob;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class BackfillCommand extends Command
{
    protected $signature = 'analytics:school-daily-backfill {--from=} {--to=} {--confirm}';

    protected $description = 'Backfill jrn_school_analytics_daily for an explicit date range';

    public function handle(SchoolAnalyticsJob $job): int
    {
        $from = $this->option(key: 'from');
        $to = $this->option(key: 'to');
        if (! is_string($from) || ! is_string($to) || $from === '' || $to === '') {
            $this->error('Both --from and --to are required (Y-m-d).');

            return self::FAILURE;
        }

        if (! $this->option(key: 'confirm')) {
            $this->error('Backfill requires --confirm.');

            return self::FAILURE;
        }

        $window = IncrementalWindow::backfill(
            from: new DateTimeImmutable($from),
            to: new DateTimeImmutable($to),
        );
        $runAt = new DateTimeImmutable('now', timezone: new \DateTimeZone('UTC'));
        $dates = $window->dates(runAt: $runAt);

        foreach ($dates as $date) {
            Log::info('analytics.school_daily.backfill.rewrite', ['date' => $date->format('Y-m-d')]);
            $this->line('Rewriting '.$date->format('Y-m-d'));
        }

        $job->run(runAt: $runAt, window: $window);

        return self::SUCCESS;
    }
}
