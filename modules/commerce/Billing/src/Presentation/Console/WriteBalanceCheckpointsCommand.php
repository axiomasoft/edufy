<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Ledger\WriteCheckpoints;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class WriteBalanceCheckpointsCommand extends Command
{
    protected $signature = 'billing:checkpoints';

    protected $description = 'Write balance checkpoints for credit accounts.';

    public function handle(WriteCheckpoints|false|null $writer = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('commerce.console.writebalancecheckpointscommand');
        $writer = OwnerAdmission::resolve($writer, WriteCheckpoints::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $result = $tenant->runFor(TenantKey::platform(), operation: fn (): array => $writer->execute());
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
