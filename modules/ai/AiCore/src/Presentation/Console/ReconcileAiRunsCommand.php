<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Run\ReconcileRunIntents;
use AiCore\Application\Run\ReconcileRunPayments;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class ReconcileAiRunsCommand extends Command
{
    protected $signature = 'ai:runs:reconcile {schoolId}';

    protected $description = 'Reconciles durable reserve/settlement outcomes and compensates orphan reservations without LLM IO.';

    public function handle(ReconcileRunIntents $reserve, ReconcileRunPayments $payments, TenantContext $tenant): int
    {
        $schoolId = (string) $this->argument('schoolId');
        $report = $tenant->runFor(new TenantKey('school', $schoolId), fn (): array => [
            'reserve' => $reserve->execute($schoolId), 'payments' => $payments->execute($schoolId),
        ]);
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
