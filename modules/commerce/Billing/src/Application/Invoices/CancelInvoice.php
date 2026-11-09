<?php

declare(strict_types=1);

namespace Billing\Application\Invoices;

use Billing\Domain\Models\Invoice;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

final readonly class CancelInvoice
{
    public function __construct(
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
        private ResolvePostpaidInvoicing|false|null $postpaid = null,
    ) {}

    public function execute(string $invoiceId, ?string $actorId = null): void
    {
        OwnerAdmission::require('commerce.application.invoices.cancelinvoice.execute');
        OwnerAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), function () use ($invoiceId, $actorId): void {
            $snapshot = Invoice::query()->whereKey($invoiceId)->firstOrFail()->attributesToArray();

            OwnerAdmission::resolve($this->machines, StateMachinePort::class)->fire(
                edge: 'invoice.cancel',
                subjectType: 'invoice',
                subjectId: $invoiceId,
                actorId: $actorId,
                payload: OwnerAdmission::resolve($this->postpaid, ResolvePostpaidInvoicing::class)->payloadForInvoice(snapshot: $snapshot),
            );
        });
    }
}
