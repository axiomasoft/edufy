<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Models\Invoice;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class CancelInvoice
{
    public function __construct(
        private StateMachinePort $machines,
        private TenantContext $tenant,
        private ResolvePostpaidInvoicing $postpaid,
    ) {}

    public function execute(string $invoiceId, ?string $actorId = null): void
    {
        $this->tenant->runPlatform(function () use ($invoiceId, $actorId): void {
            $snapshot = Invoice::query()->whereKey($invoiceId)->firstOrFail()->attributesToArray();

            $this->machines->fire(
                edge: 'invoice.cancel',
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: $this->postpaid->payloadForInvoice(snapshot: $snapshot),
            );
        });
    }
}
