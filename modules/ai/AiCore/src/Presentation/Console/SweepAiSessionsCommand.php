<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Jobs\SweepIdleSessionsJob;
use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Console\Command;

final class SweepAiSessionsCommand extends Command
{
    protected $signature = 'ai:sessions:sweep {schoolId?}';

    protected $description = 'Закрывает зависшие интерактивные AI-сессии через session.expire.';

    public function handle(SweepIdleSessionsJob|false|null $job = null, LifecycleSchoolDirectory|false|null $schools = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('ai.console.sweepaisessionscommand');
        $job = OwnerAdmission::resolve($job, SweepIdleSessionsJob::class);
        $schools = OwnerAdmission::resolve($schools, LifecycleSchoolDirectory::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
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

        $this->info("Expired {$total} idle AI session(s).");

        return self::SUCCESS;
    }
}
