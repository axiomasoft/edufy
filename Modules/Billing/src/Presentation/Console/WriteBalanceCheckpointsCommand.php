<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Ledger\WriteCheckpoints;
use Illuminate\Console\Command;
use Platform\Contracts\TenantContext;

final class WriteBalanceCheckpointsCommand extends Command
{
    protected $signature = 'billing:checkpoints';

    protected $description = 'Write balance checkpoints for credit accounts.';

    public function handle(WriteCheckpoints $writer, TenantContext $tenant): int
    {
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $result = $tenant->runPlatform(operation: fn (): array => $writer->execute());
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
