<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\Invoice;
use LogicException;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class MarkInvoicePaid
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private ResolvePostpaidInvoicing $postpaid,
    ) {}

    public function execute(string $invoiceId, ?string $actorId = null): void
    {
        $this->tenant->runPlatform(function () use ($invoiceId, $actorId): void {
            $invoice = Invoice::query()->whereKey($invoiceId)->firstOrFail();
            $value = $invoice->status->value;

            $edge = match ($value) {
                InvoiceStatus::Issued->value => 'invoice.pay',
                InvoiceStatus::Overdue->value => 'invoice.pay_overdue',
                default => throw new LogicException('Invoice must be issued or overdue before marking paid.'),
            };

            $this->machines->fire(
                edge: $edge,
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: $this->postpaid->payloadForInvoice(snapshot: $invoice->attributesToArray()),
            );
        });
    }
}
