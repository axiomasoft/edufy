<?php

declare(strict_types=1);

namespace Government\Presentation\Console;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use Government\Application\Reporting\SchoolFactsBackfill;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class BackfillSchoolFactsCommand extends Command
{
    protected $signature = 'government:facts:backfill {--school= : School UUID} {--from= : First date, inclusive} {--to= : Last date, inclusive}
        {--form=daily_dashboard : daily_dashboard, academic_year, contingent_counts or report_counts}
        {--year-start= : Annual period start} {--academic-year-id= : Report academic year UUID} {--min-cell=5 : Daily suppression threshold}
        {--limit=31 : Maximum dates to attempt in this batch (1-366)} {--after= : Resume after this date, exclusive}
        {--refresh : Re-read completed requests to obtain owner corrections}
        {--dry-run : Print contract-validated requests without SQL or HTTP}';

    protected $description = 'Resume school facts input requests without publishing government reports';

    public function handle(TenantContext $tenant): int
    {
        try {
            $school = (string) $this->option('school');
            $form = (string) $this->option('form');
            if (! Str::isUuid($school) || ! in_array($form, ['daily_dashboard', 'academic_year', 'contingent_counts', 'report_counts'], true)) {
                throw new InvalidArgumentException('A school UUID and a supported form are required.');
            }
            $from = $this->date((string) $this->option('from'));
            $to = $this->date((string) $this->option('to'));
            if ($from > $to) {
                throw new InvalidArgumentException('The first date must not follow the last date.');
            }
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 366]]);
            if ($limit === false) {
                throw new InvalidArgumentException('limit must be between 1 and 366.');
            }
            $start = $from;
            if ($this->option('after') !== null) {
                $after = $this->date((string) $this->option('after'));
                if ($after < $from || $after > $to) {
                    throw new InvalidArgumentException('after must lie within the requested date range.');
                }
                $start = $after->addDay();
            }
            $extra = [];
            if ($form === 'daily_dashboard') {
                $threshold = filter_var($this->option('min-cell'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
                if ($threshold === false) {
                    throw new InvalidArgumentException('min-cell must be between 1 and 100.');
                }
                $extra['min_cell'] = $threshold;
            } elseif (in_array($form, ['contingent_counts', 'report_counts'], true)) {
                $extra['year_start'] = $this->date((string) $this->option('year-start'))->toDateString();
                if ($extra['year_start'] > $from->toDateString()) {
                    throw new InvalidArgumentException('year-start must not follow the first snapshot date.');
                }
                if ($form === 'report_counts') {
                    $extra['academic_year_id'] = (string) $this->option('academic-year-id');
                    if (! Str::isUuid($extra['academic_year_id'])) {
                        throw new InvalidArgumentException('A report academic year UUID is required.');
                    }
                }
            }
            $dryRun = (bool) $this->option('dry-run');
            $refresh = (bool) $this->option('refresh');
            $tenant->runFor(new TenantKey('school', $school), function () use ($school, $form, $start, $to, $extra, $dryRun, $refresh, $limit): void {
                $backfill = $dryRun ? null : app(SchoolFactsBackfill::class);
                $contracts = $dryRun ? app(ContractCatalog::class) : null;
                $attempted = 0;
                $last = null;
                for ($date = $start; $date <= $to && $attempted < $limit; $date = $date->addDay()) {
                    $attempted++;
                    $last = $date;
                    $field = match ($form) {
                        'daily_dashboard' => 'day', 'academic_year' => 'date', default => 'snapshot_date'
                    };
                    $request = ['school_id' => $school, 'form' => $form, $field => $date->toDateString()] + $extra;
                    if ($dryRun) {
                        if ($contracts->validator()->validate($request, SchemaValidator::BASE.'school/http/v1/facts.read.request.schema.json#/properties/payload') !== []) {
                            throw new InvalidArgumentException('Invalid school facts backfill request.');
                        }
                        $this->line(json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

                        continue;
                    }
                    $outcome = $backfill->run($request, $refresh);
                    $this->line($date->toDateString().' '.$outcome);
                }
                if ($last !== null && $last < $to) {
                    $this->line('Next batch: --after='.$last->toDateString());
                }
            });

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
