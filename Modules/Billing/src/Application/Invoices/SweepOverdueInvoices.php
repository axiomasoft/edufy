<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\Invoice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class SweepOverdueInvoices
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
    ) {}

    public function execute(): int
    {
        return $this->tenant->runPlatform(function (): int {
            $count = 0;
            $today = now()->toDateString();

            Invoice::query()
                ->where('status', InvoiceStatus::Issued->value)
                ->whereNotNull('due_at')
                ->where('due_at', '<', $today)
                ->orderBy('id')
                ->pluck('id')
                ->each(function (mixed $invoiceId) use (&$count): void {
                    if (! is_string($invoiceId)) {
                        return;
                    }

                    $this->machines->fire(
                        edge: 'invoice.overdue',
                        subjectType: 'invoice',
                        subjectId: $invoiceId,
                        actorId: null,
                    );
                    $count++;
                });

            return $count;
        });
    }
}
