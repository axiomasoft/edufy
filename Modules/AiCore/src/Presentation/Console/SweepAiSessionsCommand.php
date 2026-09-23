<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Jobs\SweepIdleSessionsJob;
use Illuminate\Console\Command;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Contracts\TenantContext;

final class SweepAiSessionsCommand extends Command
{
    protected $signature = 'ai:sessions:sweep {schoolId?}';

    protected $description = 'Закрывает зависшие интерактивные AI-сессии через session.expire.';

    public function handle(SweepIdleSessionsJob $job, LifecycleSchoolDirectory $schools, TenantContext $tenant): int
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

        $this->info("Expired {$total} idle AI session(s).");

        return self::SUCCESS;
    }
}
