<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Reconciliation\ReconcileChain;
use Illuminate\Console\Command;
use Edufy\Kernel\Tenancy\TenantContext;

final class ReconcileChainCommand extends Command
{
    protected $signature = 'billing:reconcile:chain {--full : Replay the full ledger history instead of the checkpoint tail}';

    protected $description = 'Reconcile credit ledger chain continuity from the last checkpoint tail.';

    public function handle(ReconcileChain|false|null $reconciler = null, TenantContext|false|null $tenant = null): int
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.console.reconcilechaincommand');
        $reconciler = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($reconciler, \Billing\Application\Reconciliation\ReconcileChain::class);
        $tenant = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $fullReplay = (bool) $this->option('full');
        $result = $tenant->runPlatform(
            operation: fn (): array => $reconciler->execute(fullReplay: $fullReplay),
        );

        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
