<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Jobs\SweepIdleSessionsJob;
use Illuminate\Console\Command;
use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use Edufy\Kernel\Tenancy\TenantContext;

final class SweepAiSessionsCommand extends Command
{
    protected $signature = 'ai:sessions:sweep {schoolId?}';

    protected $description = 'Закрывает зависшие интерактивные AI-сессии через session.expire.';

    public function handle(SweepIdleSessionsJob|false|null $job = null, LifecycleSchoolDirectory|false|null $schools = null, TenantContext|false|null $tenant = null): int
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.console.sweepaisessionscommand');
        $job = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($job, \AiCore\Application\Jobs\SweepIdleSessionsJob::class);
        $schools = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($schools, \AiCore\Application\Ports\Platform\LifecycleSchoolDirectory::class);
        $tenant = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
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
