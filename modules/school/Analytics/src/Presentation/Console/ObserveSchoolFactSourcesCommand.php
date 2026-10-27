<?php

declare(strict_types=1);

namespace Analytics\Presentation\Console;

use Contingent\Infrastructure\Reporting\ContingentSourceCheckpoints;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Journal\Infrastructure\Reporting\JournalSourceCheckpoints;

final class ObserveSchoolFactSourcesCommand extends Command
{
    protected $signature = 'analytics:school-fact-sources-observe
        {--school= : School UUID} {--from= : Interval start} {--to= : Interval end}
        {--source=contingent : journal (one day) or contingent (at most 366 days)}
        {--row-limit=10000 : Maximum rows per source family (1-10000)}';

    protected $description = 'Collect partial source observations without publishing facts or claiming historical completeness';

    public function handle(TenantContext $tenant, JournalSourceCheckpoints $journal, ContingentSourceCheckpoints $contingent): int
    {
        try {
            $school = (string) $this->option('school');
            $source = (string) $this->option('source');
            $from = (string) $this->option('from');
            $to = (string) $this->option('to');
            $limit = filter_var($this->option('row-limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
            if (! Str::isUuid($school) || ! in_array($source, ['journal', 'contingent'], true) || $limit === false
                || ($source === 'journal' && $from !== $to)) {
                throw new InvalidArgumentException('A school UUID, supported source and bounded interval/row limit are required.');
            }
            $observation = $tenant->runFor(new TenantKey('school', $school), fn () => DB::transaction(
                fn () => $source === 'journal' ? $journal->observe($school, $from, $limit) : $contingent->observe($school, $from, $to, $limit),
            ));
            $this->line(json_encode($observation->only(['school_id', 'period_from', 'period_to', 'source_revision', 'completeness', 'row_counts', 'gaps']), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
