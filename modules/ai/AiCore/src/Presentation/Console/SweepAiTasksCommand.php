<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Jobs\SweepStaleRunsJob;
use Illuminate\Console\Command;
use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Kernel\Tenancy\TenantContext;

final class SweepAiTasksCommand extends Command
{
    protected $signature = 'ai:tasks:sweep {schoolId?}';

    protected $description = 'Переводит зависшие ai_tasks из running в failed(timeout); awaiting_confirmation не трогает.';

    public function handle(SweepStaleRunsJob|false|null $job = null, TenantContext|false|null $tenant = null, LifecycleSchoolDirectory|false|null $schools = null): int
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.console.sweepaitaskscommand');
        $job = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($job, \AiCore\Application\Jobs\SweepStaleRunsJob::class);
        $tenant = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
        $schools = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($schools, \AiCore\Application\Ports\Platform\LifecycleSchoolDirectory::class);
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
