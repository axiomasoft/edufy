<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Reconciliation\ReconcileCreditBijection;
use Illuminate\Console\Command;
use Platform\Contracts\TenantContext;

final class ReconcileCreditsCommand extends Command
{
    protected $signature = 'ai:reconcile:credits';

    protected $description = 'Reconcile completed AI tasks and ledger consume bijection.';

    public function handle(ReconcileCreditBijection $reconciler, TenantContext $tenant): int
    {
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $result = $reconciler->execute();
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
