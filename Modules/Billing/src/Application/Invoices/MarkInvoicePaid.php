<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Enums\InvoiceStatus;
use Billing\Domain\Models\Invoice;
use LogicException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MarkInvoicePaid
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private ResolvePostpaidInvoicing|false|null $postpaid = null,
    ) {}

    public function execute(string $invoiceId, ?string $actorId = null): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.markinvoicepaid.execute');
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($invoiceId, $actorId): void {
            $invoice = Invoice::query()->whereKey($invoiceId)->firstOrFail();
            $value = $invoice->status->value;

            $edge = match ($value) {
                InvoiceStatus::Issued->value => 'invoice.pay',
                InvoiceStatus::Overdue->value => 'invoice.pay_overdue',
                default => throw new LogicException('Invoice must be issued or overdue before marking paid.'),
            };

            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: $edge,
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->postpaid, \Billing\Application\Invoices\ResolvePostpaidInvoicing::class)->payloadForInvoice(snapshot: $invoice->attributesToArray()),
            );
        });
    }
}
