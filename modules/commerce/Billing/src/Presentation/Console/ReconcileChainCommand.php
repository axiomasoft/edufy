<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Reconciliation\ReconcileChain;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class ReconcileChainCommand extends Command
{
    protected $signature = 'billing:reconcile:chain {--full : Replay the full ledger history instead of the checkpoint tail}';

    protected $description = 'Reconcile credit ledger chain continuity from the last checkpoint tail.';

    public function handle(ReconcileChain|false|null $reconciler = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('commerce.console.reconcilechaincommand');
        $reconciler = OwnerAdmission::resolve($reconciler, ReconcileChain::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $fullReplay = (bool) $this->option('full');
        $result = $tenant->runFor(TenantKey::platform(),
            operation: fn (): array => $reconciler->execute(fullReplay: $fullReplay),
        );

        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
