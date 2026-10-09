<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Ledger\WriteCheckpoints;
use Illuminate\Console\Command;
use Edufy\Kernel\Tenancy\TenantContext;

final class WriteBalanceCheckpointsCommand extends Command
{
    protected $signature = 'billing:checkpoints';

    protected $description = 'Write balance checkpoints for credit accounts.';

    public function handle(WriteCheckpoints|false|null $writer = null, TenantContext|false|null $tenant = null): int
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.console.writebalancecheckpointscommand');
        $writer = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($writer, \Billing\Application\Ledger\WriteCheckpoints::class);
        $tenant = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $result = $tenant->runPlatform(operation: fn (): array => $writer->execute());
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
