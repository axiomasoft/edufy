<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Models\Invoice;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class CancelInvoice
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private ResolvePostpaidInvoicing|false|null $postpaid = null,
    ) {}

    public function execute(string $invoiceId, ?string $actorId = null): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.invoices.cancelinvoice.execute');
        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runPlatform(function () use ($invoiceId, $actorId): void {
            $snapshot = Invoice::query()->whereKey($invoiceId)->firstOrFail()->attributesToArray();

            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
                edge: 'invoice.cancel',
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->postpaid, \Billing\Application\Invoices\ResolvePostpaidInvoicing::class)->payloadForInvoice(snapshot: $snapshot),
            );
        });
    }
}
