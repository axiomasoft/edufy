<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Invoices\SweepOverdueInvoices;
use Illuminate\Console\Command;

final class SweepOverdueCommand extends Command
{
    protected $signature = 'billing:invoices:sweep-overdue';

    protected $description = 'Move issued invoices past due_at to overdue status';

    public function handle(SweepOverdueInvoices $sweep): int
    {
        $count = $sweep->execute();
        $this->info("Marked {$count} invoice(s) as overdue.");

        return self::SUCCESS;
    }
}
