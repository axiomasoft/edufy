<?php

declare(strict_types=1);

namespace Analytics\Presentation\Console;

use Analytics\Application\Government\HistoricalSchoolFacts;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class ReplaySchoolFactsCommand extends Command
{
    protected $signature = 'analytics:school-facts-replay
        {--school= : School UUID} {--from= : First historical date, inclusive} {--to= : Last historical date, inclusive}
        {--form=daily_dashboard : daily_dashboard, academic_year, contingent_counts or report_counts}
        {--year-start= : Annual period start} {--academic-year-id= : Report academic year UUID}
        {--min-cell=5 : Daily suppression threshold (1-100)} {--limit=31 : Maximum dates in this batch (1-366)}
        {--after= : Resume after this date, exclusive} {--refresh : Republish previously checkpointed requests}
        {--dry-run : Print validated requests without SQL or publication} {--confirm : Confirm local publication writes}';

    protected $description = 'Replay known historical school facts to the outbox without asserting complete history';

    public function handle(TenantContext $tenant, HistoricalSchoolFacts $replay): int
    {
        try {
            $school = (string) $this->option('school');
            $form = (string) $this->option('form');
            if (! Str::isUuid($school) || ! in_array($form, ['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts'], true)) {
                throw new InvalidArgumentException('A school UUID and a supported form are required.');
            }
            $from = $this->date((string) $this->option('from'));
            $to = $this->date((string) $this->option('to'));
            if ($from > $to || $to >= CarbonImmutable::today('UTC')) {
                throw new InvalidArgumentException('The date range must be ordered and entirely historical.');
            }
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 366]]);
            if ($limit === false) {
                throw new InvalidArgumentException('limit must be between 1 and 366.');
            }
            $start = $from;
            if ($this->option('after') !== null) {
                $after = $this->date((string) $this->option('after'));
                if ($after < $from || $after > $to) {
                    throw new InvalidArgumentException('after must lie within the requested range.');
                }
                $start = $after->addDay();
            }
            $extra = [];
            if ($form === 'daily_dashboard') {
                $threshold = filter_var($this->option('min-cell'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
                if ($threshold === false) {
                    throw new InvalidArgumentException('min-cell must be between 1 and 100.');
                }
                $extra = ['min_cell' => $threshold];
            } elseif (in_array($form, ['contingent_counts', 'report_counts'], true)) {
                $yearStart = $this->date((string) $this->option('year-start'));
                if ($yearStart > $from) {
                    throw new InvalidArgumentException('year-start must not follow the first snapshot.');
                }
                $extra = ['year_start' => $yearStart->toDateString()];
                if ($form === 'report_counts') {
                    $yearId = (string) $this->option('academic-year-id');
                    if (! Str::isUuid($yearId)) {
                        throw new InvalidArgumentException('A report academic year UUID is required.');
                    }
                    $extra['academic_year_id'] = $yearId;
                }
            }
            $dryRun = (bool) $this->option('dry-run');
            if (! $dryRun && ! $this->option('confirm')) {
                throw new InvalidArgumentException('Publication requires --confirm.');
            }
            $requests = [];
            for ($date = $start; $date <= $to && count($requests) < $limit; $date = $date->addDay()) {
                $field = match ($form) {
                    'daily_dashboard' => 'day', 'academic_year' => 'date', default => 'snapshot_date',
                };
                $request = ['school_id' => $school, 'form' => $form, $field => $date->toDateString()] + $extra;
                $replay->validate($request);
                $requests[$date->toDateString()] = $request;
            }
            $tenant->runFor(new TenantKey('school', $school), function () use ($requests, $dryRun, $replay): void {
                foreach ($requests as $day => $request) {
                    if ($dryRun) {
                        $this->line(json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
                    } else {
                        $result = $replay->run($request, (bool) $this->option('refresh'));
                        $this->line($day.' '.$result['outcome'].' '.$result['completeness']);
                    }
                }
            });
            $last = array_key_last($requests);
            if ($last !== null && $last < $to->toDateString()) {
                $this->line('Next batch: --after='.$last);
            }

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }

    private function date(string $value): CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) || ! CarbonImmutable::hasFormatWithModifiers($value, 'Y-m-d')) {
            throw new InvalidArgumentException('Dates must use valid YYYY-MM-DD values.');
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
        if ($date->toDateString() !== $value) {
            throw new InvalidArgumentException('Dates must use valid YYYY-MM-DD values.');
        }

        return $date;
    }
}
