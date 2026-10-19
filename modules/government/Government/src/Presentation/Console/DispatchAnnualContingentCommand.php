<?php

declare(strict_types=1);

namespace Government\Presentation\Console;

use Government\Domain\Reporting\Jobs\DispatchAnnualContingentSnapshot;
use Illuminate\Console\Command;

final class DispatchAnnualContingentCommand extends Command
{
    protected $signature = 'government:annual-contingent:dispatch {requestKey : Stable owner request key} {snapshotDate : Explicit trusted YYYY-MM-DD filing date}';

    protected $description = 'Commit an annual snapshot intent without fetching School facts or selecting a filing schedule.';

    public function handle(DispatchAnnualContingentSnapshot $dispatcher): int
    {
        $generation = $dispatcher->dispatch((string) $this->argument('requestKey'), (string) $this->argument('snapshotDate'));
        $this->info($generation->id);

        return self::SUCCESS;
    }
}
