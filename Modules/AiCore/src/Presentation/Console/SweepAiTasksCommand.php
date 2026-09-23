<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Jobs\SweepStaleRunsJob;
use Illuminate\Console\Command;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\TenantContext;

final class SweepAiTasksCommand extends Command
{
    protected $signature = 'ai:tasks:sweep {schoolId?}';

    protected $description = 'Переводит зависшие ai_tasks из running в failed(timeout); awaiting_confirmation не трогает.';

    public function handle(SweepStaleRunsJob $job, TenantContext $tenant, LifecycleSchoolDirectory $schools): int
    {
        $schoolId = $this->argument('schoolId');
        $total = 0;

        try {
            if (is_string($schoolId)) {
                $total = $job->sweep(schoolId: $schoolId);
            } else {
                foreach ($schools->schoolIds() as $id) {
                    $total += $job->sweep(schoolId: $id);
                }
            }
        } finally {
            $tenant->clear();
        }

        $this->info("Swept {$total} stale ai task(s).");

        return self::SUCCESS;
    }
}
