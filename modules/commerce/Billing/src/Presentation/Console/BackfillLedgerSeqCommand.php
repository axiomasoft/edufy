<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Ledger\BackfillLedgerSeq;
use Illuminate\Console\Command;
use Edufy\Kernel\Tenancy\TenantContext;

final class BackfillLedgerSeqCommand extends Command
{
    protected $signature = 'billing:ledger:backfill-seq {--apply : Write NULL seq from the prev_entry_id walk}';

    protected $description = 'Inspect or backfill credit ledger seq from the canonical prev_entry_id chain.';

    public function handle(BackfillLedgerSeq|false|null $backfill = null, TenantContext|false|null $tenant = null): int
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.console.backfillledgerseqcommand');
        $backfill = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($backfill, \Billing\Application\Ledger\BackfillLedgerSeq::class);
        $tenant = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $exit = self::FAILURE;
        $tenant->runPlatform(operation: function () use ($backfill, &$exit): void {
            $report = $backfill->inspect();
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));

            if ($report['broken'] !== []) {
                $this->error('Broken or branching chain: backfill stopped.');
                $exit = self::FAILURE;

                return;
            }

            if (! $this->option('apply')) {
                $exit = self::SUCCESS;

                return;
            }

            $applied = $backfill->apply();
            $this->line(json_encode($applied, JSON_THROW_ON_ERROR));
            $exit = self::SUCCESS;
        });

        return $exit;
    }
}
