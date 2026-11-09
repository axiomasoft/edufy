<?php

declare(strict_types=1);

namespace Government\Presentation\Console;

use DateTimeImmutable;
use DateTimeZone;
use Government\Domain\Showcase\IncrementalWindow;
use Government\Domain\Showcase\Jobs\DispatchDailyStatsRebuild;
use Illuminate\Console\Command;

final class DispatchDailyStatsCommand extends Command
{
    protected $signature = 'government:daily-stats:dispatch {requestKey?} {--from=} {--to=}';

    protected $description = 'Persist a daily stats rebuild request; default: one nightly D-1 request in UTC.';

    public function handle(DispatchDailyStatsRebuild $dispatcher): int
    {
        $runAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $from = $this->option('from');
        $to = $this->option('to');
        $key = $this->argument('requestKey');
        if (($from === null) !== ($to === null) || ($from !== null && $key === null)) {
            $this->error('Backfill requires a request key and both --from and --to (YYYY-MM-DD).');

            return self::FAILURE;
        }
        $window = null;
        if ($from !== null) {
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $from, new DateTimeZone('UTC'));
            $end = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $to, new DateTimeZone('UTC'));
            if ($start === false || $end === false || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to) {
                $this->error('Backfill dates must be valid YYYY-MM-DD dates.');

                return self::FAILURE;
            }
            $window = IncrementalWindow::backfill($start, $end);
        }
        $generation = $dispatcher->dispatch($key ?? 'nightly:'.$runAt->format('Y-m-d'), $runAt, $window);
        $this->info($generation->id);

        return self::SUCCESS;
    }
}
