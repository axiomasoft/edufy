<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Reconciliation\ReconcileCreditBijection;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Console\Command;

final class ReconcileCreditsCommand extends Command
{
    protected $signature = 'ai:reconcile:credits';

    protected $description = 'Reconcile completed AI tasks and ledger consume bijection.';

    public function handle(ReconcileCreditBijection|false|null $reconciler = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('ai.console.reconcilecreditscommand');
        $reconciler = OwnerAdmission::resolve($reconciler, ReconcileCreditBijection::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $result = $reconciler->execute();
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
