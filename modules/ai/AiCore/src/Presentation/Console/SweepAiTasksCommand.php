<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Jobs\SweepStaleRunsJob;
use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Console\Command;

final class SweepAiTasksCommand extends Command
{
    protected $signature = 'ai:tasks:sweep {schoolId?}';

    protected $description = 'Удерживает зависшие AI executions как uncertain; деньги и task/slot не освобождает.';

    public function handle(SweepStaleRunsJob|false|null $job = null, TenantContext|false|null $tenant = null, LifecycleSchoolDirectory|false|null $schools = null): int
    {
        OwnerAdmission::require('ai.console.sweepaitaskscommand');
        $job = OwnerAdmission::resolve($job, SweepStaleRunsJob::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        $schoolId = $this->argument('schoolId');
        $total = 0;

        try {
            if (is_string($schoolId)) {
                $total = $job->sweep(schoolId: $schoolId);
            } else {
                $schools = OwnerAdmission::resolve($schools, LifecycleSchoolDirectory::class);
                foreach ($schools->schoolIds() as $id) {
                    $total += $job->sweep(schoolId: $id);
                }
            }
        } finally {
            $tenant->clear();
        }

        $this->info("Retained {$total} stale execution(s) as uncertain for operator review.");

        return self::SUCCESS;
    }
}
