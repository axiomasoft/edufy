<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Ports\Platform\LifecycleSchoolDirectory;
use AiCore\Application\Run\MaintainRunLeases;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class MaintainAiRunLeasesCommand extends Command
{
    protected $signature = 'ai:runs:leases {schoolId?}';

    protected $description = 'Maintains bounded in-flight reservation leases independently of blocking provider workers; never dispatches LLM work.';

    public function handle(MaintainRunLeases $leases, TenantContext $tenant): int
    {
        $school = $this->argument('schoolId');
        $report = [];
        foreach (is_string($school) ? [$school] : $this->laravel->make(LifecycleSchoolDirectory::class)->schoolIds() as $id) {
            $report[$id] = $tenant->runFor(new TenantKey('school', $id), fn (): array => $leases->execute($id));
        }
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
