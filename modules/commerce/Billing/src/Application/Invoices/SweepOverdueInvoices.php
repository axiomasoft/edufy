<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\Invoice;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

final readonly class SweepOverdueInvoices
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function execute(): int
    {
        OwnerAdmission::require('commerce.application.invoices.sweepoverdueinvoices.execute');

        return OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function (): int {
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

                    OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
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
